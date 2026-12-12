<?php

declare(strict_types=1);

namespace iikiti\Extension\PrivacyDsar\Service;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Mail\DeliveryMode;
use iikiti\CMS\Mail\EmailSenderInterface;
use iikiti\CMS\Mail\OutboundEmail;
use iikiti\CMS\Privacy\DataSubjectContributorRegistry;
use iikiti\CMS\Privacy\DataSubjectErasureContext;
use iikiti\CMS\Privacy\DataSubjectErasureOutcome;
use iikiti\CMS\Privacy\DataSubjectExportContext;
use iikiti\CMS\Privacy\DataSubjectIdentifier;
use iikiti\CMS\Privacy\ErasureStrategy;
use iikiti\Extension\PrivacyDsar\Entity\DsarRequest;
use iikiti\Extension\PrivacyDsar\Entity\DsarRequestItem;
use iikiti\Extension\PrivacyDsar\Mail\DsarEmailSenderProvider;
use iikiti\Extension\PrivacyDsar\Repository\DsarRequestRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\Mime\Address;

/**
 * Orchestrates DSAR export and erasure execution across all registered
 * {@see \iikiti\CMS\Privacy\DataSubjectContributorInterface} services in priority order
 * with atomic execution claims, per-contributor transaction isolation, EM reset recovery,
 * and zero-PII compliance proof.
 */
final readonly class DsarOrchestrator
{
	public function __construct(
		private ManagerRegistry $managerRegistry,
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
		private DataSubjectContributorRegistry $contributors,
		private DsarRequestRepository $requests,
		private DsarRequestManager $requestManager,
		private DsarEmailCipher $cipher,
		private DsarExportPackageBuilder $packageBuilder,
		private PrivacyDsarSettings $settings,
		private AuditRecorder $auditRecorder,
		#[AutowireServiceClosure(EmailSenderInterface::class)]
		private ?\Closure $emailSenderFactory = null,
		private ?LoggerInterface $logger = null,
	) {
	}

	public function execute(string $requestUuid): DsarRequest
	{
		$request = $this->requests->findByUuid($requestUuid);
		if (!$request instanceof DsarRequest) {
			throw new \InvalidArgumentException(sprintf('DSAR request "%s" not found.', $requestUuid));
		}

		// Refuse unverified, in-progress, or terminal requests.
		if (!\in_array($request->getStatus(), [
			DsarRequest::STATUS_VERIFIED,
			DsarRequest::STATUS_FAILED,
		], true)) {
			return $request;
		}

		// Erasure approval gate.
		if (
			DsarRequest::TYPE_ERASURE === $request->getRequestType() &&
			$this->settings->requiresApprovalForErasure($request->getSiteId()) &&
			null === $request->getApprovedAt()
		) {
			$request->setStatus(DsarRequest::STATUS_AWAITING_APPROVAL);
			$this->activeEm()->flush();

			return $request;
		}

		// Atomic execution claim prevents concurrent workers from racing on the same DSAR.
		$requestsTable = $this->tableNames->resolve('dsar_requests');
		$claimed = $this->connection->executeStatement(
			sprintf(
				"UPDATE %s SET status = :inProgress, updated_at = date_trunc('second', NOW())
				 WHERE request_uuid = :uuid AND status IN (:verified, :failed)",
				$requestsTable,
			),
			[
				'inProgress' => DsarRequest::STATUS_IN_PROGRESS,
				'uuid' => $requestUuid,
				'verified' => DsarRequest::STATUS_VERIFIED,
				'failed' => DsarRequest::STATUS_FAILED,
			],
		);
		if (1 !== $claimed) {
			$this->activeEm()->refresh($request);

			return $request;
		}
		$this->activeEm()->refresh($request);

		$subject = $this->resolveSubjectIdentifier($request);
		$isErasure = DsarRequest::TYPE_ERASURE === $request->getRequestType();

		$exportResults = [];
		$hasFailures = false;
		$hasExceptions = false;
		$proofItems = [];

		foreach ($this->contributors->all() as $contributor) {
			$em = $this->activeEm();
			$request = $em->getRepository(DsarRequest::class)->findOneBy(['requestUuid' => $requestUuid]);
			if (!$request instanceof DsarRequest) {
				throw new \RuntimeException(sprintf('DSAR request "%s" vanished during execution.', $requestUuid));
			}

			$key = $contributor->getContributorKey();
			$item = $em->getRepository(DsarRequestItem::class)->findOneBy(['request' => $request, 'contributorKey' => $key]);
			if (!$item instanceof DsarRequestItem) {
				$item = new DsarRequestItem($request, $key, $contributor->getPluginSlug());
				$em->persist($item);
			}

			// For erasure retries, skip already-completed items; for exports, always collect all contributors
			// so the rebuilt ZIP is complete.
			if ($isErasure && DsarRequestItem::STATUS_COMPLETED === $item->getStatus()) {
				$proofItems[] = [
					'contributorKey' => $key,
					'pluginSlug' => $contributor->getPluginSlug(),
					'outcome' => $item->getOutcome(),
					'recordCount' => $item->getRecordCount(),
					'affectedCount' => $item->getAffectedCount(),
					'retainedCount' => $item->getRetainedCount(),
				];
				continue;
			}

			$item->markStarted();
			$em->flush();

			try {
				$this->connection->beginTransaction();
				if ($isErasure) {
					$strategy = ErasureStrategy::tryFrom($request->getErasureStrategy()) ?? ErasureStrategy::ANONYMIZE;
					$erasureContext = new DataSubjectErasureContext(
						strategy: $strategy,
						allowLegalHoldOverride: $request->isLegalHoldOverride(),
						siteId: $request->getSiteId(),
						requestUuid: $request->getRequestUuid(),
					);
					$res = $contributor->eraseSubjectData($subject, $erasureContext);
					$this->connection->commit();

					$item->setOutcome($res->outcome->value)->
						setAffectedCount($res->affectedCount)->
						setRetainedCount($res->retainedCount)->
						setLegalHoldReason($res->legalHoldReason)->
						setBlockingReason($res->blockingReason)->
						setDetailsJson($res->details)->
						markFinished(DsarRequestItem::STATUS_COMPLETED);

					if (\in_array($res->outcome, [DataSubjectErasureOutcome::BLOCKED, DataSubjectErasureOutcome::RETAINED_LEGAL_HOLD], true)) {
						$hasExceptions = true;
					}
				} else {
					$exportContext = new DataSubjectExportContext(
						includeAttachments: $this->settings->includeAttachmentsInExport($request->getSiteId()),
						maxRecordsPerCategory: 10_000,
						siteId: $request->getSiteId(),
					);
					$res = $contributor->exportSubjectData($subject, $exportContext);
					$this->connection->commit();

					$exportResults[] = $res;
					$item->setOutcome($res->recordCount > 0 ? 'exported' : 'no_data')->
						setRecordCount($res->recordCount)->
						setDetailsJson(['attachments' => \count($res->attachments)])->
						markFinished(DsarRequestItem::STATUS_COMPLETED);
				}

				$this->activeEm()->flush();
				$proofItems[] = [
					'contributorKey' => $key,
					'pluginSlug' => $contributor->getPluginSlug(),
					'outcome' => $item->getOutcome(),
					'recordCount' => $item->getRecordCount(),
					'affectedCount' => $item->getAffectedCount(),
					'retainedCount' => $item->getRetainedCount(),
				];
			} catch (\Throwable $e) {
				if ($this->connection->isTransactionActive()) {
					$this->connection->rollBack();
				}
				$hasFailures = true;
				$this->logger?->error('DSAR contributor failed', [
					'request_uuid' => $requestUuid,
					'contributor_key' => $key,
					'exception' => $e,
				]);
				if (!$this->activeEm()->isOpen()) {
					$this->managerRegistry->resetManager();
				}
				// Persist sanitized failure state via DBAL (never store raw exception text that may contain PII).
				$itemsTable = $this->tableNames->resolve('dsar_request_items');
				$this->connection->executeStatement(
					sprintf(
						'UPDATE %s SET status = :status, error_message = :err, finished_at = NOW() WHERE request_id = :rid AND contributor_key = :key',
						$itemsTable,
					),
					[
						'status' => DsarRequestItem::STATUS_FAILED,
						'err' => sprintf('%s (see server logs)', $e::class),
						'rid' => $request->getId(),
						'key' => $key,
					],
				);
			}
		}

		$em = $this->activeEm();
		$request = $em->getRepository(DsarRequest::class)->findOneBy(['requestUuid' => $requestUuid]);
		if (!$request instanceof DsarRequest) {
			throw new \RuntimeException(sprintf('DSAR request "%s" not found after execution.', $requestUuid));
		}

		// Fail closed: never mark completed or finalize proof_hash while any contributor failed.
		if ($hasFailures) {
			$request->setStatus(DsarRequest::STATUS_FAILED);
			$em->flush();
			$this->auditRecorder->record(
				summary: sprintf('DSAR %s request %s failed with contributor errors', $request->getRequestType(), $request->getRequestUuid()),
				action: 'dsar_request_failed',
				objectType: 'DsarRequest',
				objectId: $request->getId(),
				details: [
					'request_uuid' => $request->getRequestUuid(),
					'request_type' => $request->getRequestType(),
					'site_id' => $request->getSiteId(),
					'subject_email_hash' => $request->getSubjectEmailHash(),
					'subject_user_id' => $request->getSubjectUserId(),
				],
				siteId: $request->getSiteId(),
				actorType: 'system',
			);

			return $request;
		}

		if (!$isErasure) {
			$pkg = $this->packageBuilder->build(
				requestUuid: $request->getRequestUuid(),
				requestType: $request->getRequestType(),
				siteId: $request->getSiteId(),
				results: $exportResults,
				includeAttachments: $this->settings->includeAttachmentsInExport($request->getSiteId()),
				maxZipBytes: $this->settings->getMaxExportZipBytes($request->getSiteId()),
			);

			$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
			$expiresAt = DsarRequest::CHANNEL_PUBLIC_EMAIL === $request->getIntakeChannel() ?
				$now->modify(sprintf('+%d hours', $this->settings->getPublicExportTtlHours($request->getSiteId()))) :
				$now->modify(sprintf('+%d days', $this->settings->getExportTtlDays($request->getSiteId())));

			$request->setExportArtifact($pkg['relativePath'], $pkg['sha256'], $pkg['sizeBytes'], $expiresAt);
		}

		$completedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$proofPayload = [
			'requestUuid' => $request->getRequestUuid(),
			'siteId' => $request->getSiteId(),
			'requestType' => $request->getRequestType(),
			'intakeChannel' => $request->getIntakeChannel(),
			'erasureStrategy' => $request->getErasureStrategy(),
			'subjectUserId' => $request->getSubjectUserId(),
			'subjectEmailHash' => $request->getSubjectEmailHash(),
			'completedAt' => $completedAt->format(\DateTimeInterface::ATOM),
			'exportSha256' => $request->getExportSha256(),
			'contributors' => $proofItems,
		];
		$proofHash = hash('sha256', json_encode($proofPayload, JSON_THROW_ON_ERROR));

		$request->setProof($proofHash, $proofPayload)->
			setCompletedAt($completedAt)->
			setStatus($hasExceptions ? DsarRequest::STATUS_COMPLETED_WITH_EXCEPTIONS : DsarRequest::STATUS_COMPLETED);
		$em->flush();

		// Wire public email export download token & completion notification.
		if (!$isErasure && DsarRequest::CHANNEL_PUBLIC_EMAIL === $request->getIntakeChannel()) {
			$plainDownloadToken = $this->requestManager->issuePublicDownloadToken($request);
			$this->sendPublicExportReadyEmail($request, $subject->email, $plainDownloadToken);
		}

		$this->auditRecorder->record(
			summary: sprintf('Completed DSAR %s request %s', $request->getRequestType(), $request->getRequestUuid()),
			action: 'dsar_request_completed',
			objectType: 'DsarRequest',
			objectId: $request->getId(),
			details: [
				'request_uuid' => $request->getRequestUuid(),
				'request_type' => $request->getRequestType(),
				'site_id' => $request->getSiteId(),
				'subject_email_hash' => $request->getSubjectEmailHash(),
				'subject_user_id' => $request->getSubjectUserId(),
				'proof_hash' => $proofHash,
				'contributors_count' => \count($proofItems),
			],
			siteId: $request->getSiteId(),
			actorType: 'system',
		);

		return $request;
	}

	private function activeEm(): EntityManagerInterface
	{
		$em = $this->managerRegistry->getManager();
		if (!$em instanceof EntityManagerInterface) {
			throw new \RuntimeException('Default Doctrine manager is not an EntityManagerInterface.');
		}

		return $em;
	}

	private function sendPublicExportReadyEmail(DsarRequest $request, ?string $email, string $plainDownloadToken): void
	{
		if (null === $email || '' === $email || null === $this->emailSenderFactory) {
			return;
		}
		try {
			$sender = ($this->emailSenderFactory)();
			if (!$sender instanceof EmailSenderInterface) {
				return;
			}
			$sender->send(new OutboundEmail(
				senderKey: DsarEmailSenderProvider::EXPORT_READY,
				siteId: $request->getSiteId(),
				recipients: [new Address($email)],
				context: [
					'requestType' => $request->getRequestType(),
					'downloadToken' => $plainDownloadToken,
					'expiresAt' => $request->getExportExpiresAt()?->format(\DateTimeInterface::ATOM) ?? 'soon',
				],
				deliveryMode: DeliveryMode::Sync,
			));
		} catch (\Throwable $e) {
			$this->logger?->warning('Failed to send DSAR export-ready email', [
				'request_uuid' => $request->getRequestUuid(),
				'exception' => $e,
			]);
		}
	}

	private function resolveSubjectIdentifier(DsarRequest $request): DataSubjectIdentifier
	{
		$userId = $request->getSubjectUserId();
		$email = null;
		if (null !== $request->getSubjectEmailEncrypted()) {
			$email = $this->cipher->decrypt(
				$request->getSubjectEmailEncrypted(),
				$request->getSubjectEmailKeyId(),
				$request->getSiteId(),
				$request->getRequestUuid(),
			);
		}

		// Security invariant: public unauthenticated email intake MUST NOT auto-expand
		// email -> user_id -> sibling User emails (prevents single-inbox takeover).
		if (DsarRequest::CHANNEL_PUBLIC_EMAIL !== $request->getIntakeChannel()) {
			if (null === $userId && null !== $email) {
				$userId = $this->findUserIdByEmail($email);
			}
			if (null !== $userId && null === $email) {
				$email = $this->findPrimaryEmailForUser($userId);
			}
		}

		return new DataSubjectIdentifier(
			userId: $userId,
			email: $email,
			subjectId: $request->getSubjectId(),
			siteId: $request->getSiteId(),
		);
	}

	private function findUserIdByEmail(string $normalizedEmail): ?int
	{
		$propsTable = $this->tableNames->resolve('object_properties');
		$objectsTable = $this->tableNames->resolve('objects');
		$id = $this->connection->fetchOne(
			sprintf(
				"SELECT p.object_id
				 FROM %s p
				 INNER JOIN %s o ON o.id = p.object_id AND o.type = 'user'
				 WHERE p.name = 'emails'
				   AND jsonb_typeof(p.value::jsonb) = 'array'
				   AND EXISTS (
				       SELECT 1 FROM jsonb_array_elements_text(p.value::jsonb) elem
				       WHERE LOWER(elem) = :email
				   )
				 LIMIT 1",
				$propsTable,
				$objectsTable,
			),
			['email' => mb_strtolower(trim($normalizedEmail))],
		);

		return false !== $id && is_numeric($id) ? (int) $id : null;
	}

	private function findPrimaryEmailForUser(int $userId): ?string
	{
		$propsTable = $this->tableNames->resolve('object_properties');
		$raw = $this->connection->fetchOne(
			sprintf("SELECT value FROM %s WHERE object_id = :uid AND name = 'emails' LIMIT 1", $propsTable),
			['uid' => $userId],
		);
		if (!\is_string($raw) || '' === $raw) {
			return null;
		}
		try {
			$decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
			if (\is_array($decoded) && isset($decoded[0]) && \is_string($decoded[0])) {
				return mb_strtolower(trim($decoded[0]));
			}
		} catch (\JsonException) {
		}

		return null;
	}
}
