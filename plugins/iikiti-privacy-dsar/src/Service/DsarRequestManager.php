<?php

declare(strict_types=1);

namespace iikiti\Extension\PrivacyDsar\Service;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\User;
use iikiti\Extension\PrivacyDsar\Entity\DsarRequest;
use iikiti\Extension\PrivacyDsar\Message\ExecuteDsarRequestMessage;
use iikiti\Extension\PrivacyDsar\Repository\DsarRequestRepository;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Manages DSAR request intake, verification, approval, rejection, and download token issuance.
 */
final readonly class DsarRequestManager
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
		private DsarRequestRepository $requests,
		private DsarEmailCipher $cipher,
		private PrivacyDsarSettings $settings,
		private MessageBusInterface $messageBus,
		private AuditRecorder $auditRecorder,
	) {
	}

	public function createAdminRequest(
		User $actor,
		int $siteId,
		string $requestType,
		?int $subjectUserId,
		?string $subjectEmail,
		?string $subjectId,
		?string $erasureStrategy = null,
		bool $legalHoldOverride = false,
		?string $note = null,
	): DsarRequest {
		$this->assertValidRequestType($requestType);
		if (null === $subjectUserId && (null === $subjectEmail || '' === trim($subjectEmail)) && (null === $subjectId || '' === trim($subjectId))) {
			throw new \InvalidArgumentException('At least one of subjectUserId, subjectEmail, or subjectId is required.');
		}

		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$dueAt = $now->modify(sprintf('+%d days', $this->settings->getSlaDays($siteId)));
		$uuid = Uuid::v4()->toRfc4122();

		$request = new DsarRequest($uuid, $siteId, $requestType, DsarRequest::CHANNEL_ADMIN, $dueAt);
		$request->setSubjectUserId($subjectUserId)->
			setSubjectId($subjectId)->
			setRequesterNote($note)->
			setCreatedByUserId(null !== $actor->getId() ? (int) $actor->getId() : null)->
			setVerifiedAt($now)->
			setErasureStrategy($erasureStrategy ?? $this->settings->getDefaultErasureStrategy($siteId)->value)->
			setLegalHoldOverride($legalHoldOverride);

		if (null !== $subjectEmail && '' !== trim($subjectEmail)) {
			$enc = $this->cipher->encrypt($subjectEmail, $siteId, $uuid);
			$hash = $this->cipher->hashEmail($subjectEmail);
			$request->setSubjectEmailEncrypted($enc['ciphertext'], $enc['keyId'])->
				setSubjectEmailHash($hash['hash'], $hash['keyId']);
		}

		$request->setStatus(
			DsarRequest::TYPE_ERASURE === $requestType && $this->settings->requiresApprovalForErasure($siteId) ?
				DsarRequest::STATUS_AWAITING_APPROVAL :
				DsarRequest::STATUS_VERIFIED,
		);

		$this->entityManager->persist($request);
		$this->entityManager->flush();

		$this->auditRecorder->record(
			summary: sprintf('Created admin DSAR %s request %s', $requestType, $uuid),
			action: 'dsar_request_created',
			objectType: 'DsarRequest',
			objectId: $request->getId(),
			details: [
				'request_uuid' => $uuid,
				'request_type' => $requestType,
				'intake_channel' => DsarRequest::CHANNEL_ADMIN,
				'site_id' => $siteId,
				'subject_user_id' => $subjectUserId,
				'subject_email_hash' => $request->getSubjectEmailHash(),
			],
			siteId: $siteId,
		);

		return $request;
	}

	public function createSelfServiceRequest(User $user, int $siteId, string $requestType, ?string $note = null): DsarRequest
	{
		$this->assertValidRequestType($requestType);
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$dueAt = $now->modify(sprintf('+%d days', $this->settings->getSlaDays($siteId)));
		$uuid = Uuid::v4()->toRfc4122();
		$userId = null !== $user->getId() ? (int) $user->getId() : null;

		$request = new DsarRequest($uuid, $siteId, $requestType, DsarRequest::CHANNEL_SELF_SERVICE, $dueAt);
		$request->setSubjectUserId($userId)->
			setCreatedByUserId($userId)->
			setRequesterNote($note)->
			setVerifiedAt($now)->
			setErasureStrategy($this->settings->getDefaultErasureStrategy($siteId)->value);

		$emails = $user->getEmails() ?? [];
		if (isset($emails[0]) && \is_string($emails[0]) && '' !== trim($emails[0])) {
			$enc = $this->cipher->encrypt($emails[0], $siteId, $uuid);
			$hash = $this->cipher->hashEmail($emails[0]);
			$request->setSubjectEmailEncrypted($enc['ciphertext'], $enc['keyId'])->
				setSubjectEmailHash($hash['hash'], $hash['keyId']);
		}

		$needsApproval = DsarRequest::TYPE_ERASURE === $requestType && $this->settings->requiresApprovalForErasure($siteId);
		$request->setStatus($needsApproval ? DsarRequest::STATUS_AWAITING_APPROVAL : DsarRequest::STATUS_VERIFIED);

		$this->entityManager->persist($request);
		$this->entityManager->flush();

		$this->auditRecorder->record(
			summary: sprintf('Created self-service DSAR %s request %s', $requestType, $uuid),
			action: 'dsar_request_created',
			objectType: 'DsarRequest',
			objectId: $request->getId(),
			details: [
				'request_uuid' => $uuid,
				'request_type' => $requestType,
				'intake_channel' => DsarRequest::CHANNEL_SELF_SERVICE,
				'site_id' => $siteId,
				'subject_user_id' => $userId,
			],
			siteId: $siteId,
		);

		if (!$needsApproval) {
			$this->messageBus->dispatch(new ExecuteDsarRequestMessage($uuid));
		}

		return $request;
	}

	/**
	 * Creates (or coalesces) a public email-verified DSAR request.
	 * Returns the plain verification token only when a new request was created (for email dispatch).
	 *
	 * @return array{request: DsarRequest, plainVerificationToken: ?string}
	 */
	public function createPublicEmailRequest(int $siteId, string $requestType, string $email, ?string $note = null): array
	{
		$this->assertValidRequestType($requestType);
		$normalized = $this->cipher->normalizeEmail($email);
		$hash = $this->cipher->hashEmail($normalized);

		$existing = $this->requests->findPendingUnverifiedByEmailHashes($siteId, $requestType, [$hash['hash']]);
		if ($existing instanceof DsarRequest) {
			return ['request' => $existing, 'plainVerificationToken' => null];
		}

		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$dueAt = $now->modify(sprintf('+%d days', $this->settings->getSlaDays($siteId)));
		$expiresAt = $now->modify(sprintf('+%d hours', $this->settings->getVerificationTtlHours($siteId)));
		$uuid = Uuid::v4()->toRfc4122();
		$plainToken = bin2hex(random_bytes(32));
		$tokenHash = $this->cipher->hashToken($plainToken);

		$enc = $this->cipher->encrypt($normalized, $siteId, $uuid);
		$request = new DsarRequest($uuid, $siteId, $requestType, DsarRequest::CHANNEL_PUBLIC_EMAIL, $dueAt);
		$request->setSubjectEmailEncrypted($enc['ciphertext'], $enc['keyId'])->
			setSubjectEmailHash($hash['hash'], $hash['keyId'])->
			setRequesterNote($note)->
			setVerificationToken($tokenHash, $expiresAt)->
			setErasureStrategy($this->settings->getDefaultErasureStrategy($siteId)->value)->
			setStatus(DsarRequest::STATUS_PENDING_VERIFICATION);

		$this->entityManager->persist($request);
		$this->entityManager->flush();

		$this->auditRecorder->record(
			summary: sprintf('Created public DSAR %s request %s (pending verification)', $requestType, $uuid),
			action: 'dsar_request_created',
			objectType: 'DsarRequest',
			objectId: $request->getId(),
			details: [
				'request_uuid' => $uuid,
				'request_type' => $requestType,
				'intake_channel' => DsarRequest::CHANNEL_PUBLIC_EMAIL,
				'site_id' => $siteId,
				'subject_email_hash' => $hash['hash'],
			],
			siteId: $siteId,
			actorType: 'system',
		);

		return ['request' => $request, 'plainVerificationToken' => $plainToken];
	}

	/**
	 * Atomically verifies a single-use public verification token using PostgreSQL RETURNING.
	 */
	public function verifyPublicToken(int $siteId, string $plainToken): ?DsarRequest
	{
		$tokenHash = $this->cipher->hashToken($plainToken);
		$table = $this->tableNames->resolve('dsar_requests');

		$id = $this->connection->fetchOne(
			sprintf(
				"UPDATE %s
				 SET verified_at = date_trunc('second', NOW()),
				     verification_token_hash = NULL,
				     status = CASE
				         WHEN request_type = 'erasure' THEN :awaiting
				         ELSE :verified
				     END,
				     updated_at = date_trunc('second', NOW())
				 WHERE site_id = :siteId
				   AND verification_token_hash = :hash
				   AND verified_at IS NULL
				   AND verification_expires_at > NOW()
				 RETURNING id",
				$table,
			),
			[
				'awaiting' => $this->settings->requiresApprovalForErasure($siteId) ?
					DsarRequest::STATUS_AWAITING_APPROVAL :
					DsarRequest::STATUS_VERIFIED,
				'verified' => DsarRequest::STATUS_VERIFIED,
				'siteId' => $siteId,
				'hash' => $tokenHash,
			],
		);

		if (false === $id || !is_numeric($id)) {
			return null;
		}

		$request = $this->requests->find((int) $id);
		if (!$request instanceof DsarRequest) {
			return null;
		}
		$this->entityManager->refresh($request);

		$this->auditRecorder->record(
			summary: sprintf('Verified public DSAR %s request %s', $request->getRequestType(), $request->getRequestUuid()),
			action: 'dsar_request_verified',
			objectType: 'DsarRequest',
			objectId: $request->getId(),
			details: [
				'request_uuid' => $request->getRequestUuid(),
				'request_type' => $request->getRequestType(),
				'site_id' => $siteId,
				'subject_email_hash' => $request->getSubjectEmailHash(),
			],
			siteId: $siteId,
			actorType: 'system',
		);

		if (DsarRequest::STATUS_VERIFIED === $request->getStatus()) {
			$this->messageBus->dispatch(new ExecuteDsarRequestMessage($request->getRequestUuid()));
		}

		return $request;
	}

	public function approveAndDispatch(DsarRequest $request, User $actor): DsarRequest
	{
		if (DsarRequest::STATUS_AWAITING_APPROVAL !== $request->getStatus()) {
			throw new \DomainException(sprintf('Only requests in "%s" status can be approved (current: "%s").', DsarRequest::STATUS_AWAITING_APPROVAL, $request->getStatus()));
		}

		$actorId = null !== $actor->getId() ? (int) $actor->getId() : 0;
		$request->markApproved($actorId);
		$request->setStatus(DsarRequest::STATUS_VERIFIED);
		$this->entityManager->flush();

		$this->auditRecorder->record(
			summary: sprintf('Approved DSAR %s request %s', $request->getRequestType(), $request->getRequestUuid()),
			action: 'dsar_request_approved',
			objectType: 'DsarRequest',
			objectId: $request->getId(),
			details: [
				'request_uuid' => $request->getRequestUuid(),
				'request_type' => $request->getRequestType(),
				'site_id' => $request->getSiteId(),
				'approved_by_user_id' => $actorId,
			],
			siteId: $request->getSiteId(),
		);

		$this->messageBus->dispatch(new ExecuteDsarRequestMessage($request->getRequestUuid()));

		return $request;
	}

	public function reject(DsarRequest $request, User $actor, string $reason): DsarRequest
	{
		if (\in_array($request->getStatus(), [
			DsarRequest::STATUS_COMPLETED,
			DsarRequest::STATUS_COMPLETED_WITH_EXCEPTIONS,
			DsarRequest::STATUS_REJECTED,
			DsarRequest::STATUS_CANCELLED,
		], true)) {
			throw new \DomainException(sprintf('Cannot reject a DSAR request in terminal status "%s".', $request->getStatus()));
		}

		$existingNote = $request->getRequesterNote();
		$combinedNote = null !== $existingNote && '' !== trim($existingNote) ?
			$existingNote."\n[Rejected]: ".trim($reason) :
			'[Rejected]: '.trim($reason);

		$request->setStatus(DsarRequest::STATUS_REJECTED)->
			setRequesterNote($combinedNote);
		$this->entityManager->flush();

		$this->auditRecorder->record(
			summary: sprintf('Rejected DSAR %s request %s', $request->getRequestType(), $request->getRequestUuid()),
			action: 'dsar_request_rejected',
			objectType: 'DsarRequest',
			objectId: $request->getId(),
			details: [
				'request_uuid' => $request->getRequestUuid(),
				'request_type' => $request->getRequestType(),
				'site_id' => $request->getSiteId(),
				'rejected_by_user_id' => $actor->getId(),
			],
			siteId: $request->getSiteId(),
		);

		return $request;
	}

	public function issuePublicDownloadToken(DsarRequest $request): string
	{
		$plainToken = bin2hex(random_bytes(32));
		$request->setExportDownloadTokenHash($this->cipher->hashToken($plainToken));
		$this->entityManager->flush();

		return $plainToken;
	}

	/**
	 * Atomically consumes one download slot for a request (prevents concurrent over-download).
	 */
	public function consumeDownloadSlot(DsarRequest $request, int $maxDownloads): bool
	{
		$table = $this->tableNames->resolve('dsar_requests');
		$updated = $this->connection->executeStatement(
			sprintf(
				"UPDATE %s
				 SET export_download_count = export_download_count + 1, updated_at = date_trunc('second', NOW())
				 WHERE id = :id
				   AND export_artifact_path IS NOT NULL
				   AND export_download_count < :maxDownloads
				   AND (export_expires_at IS NULL OR export_expires_at > NOW())",
				$table,
			),
			[
				'id' => $request->getId(),
				'maxDownloads' => $maxDownloads,
			],
		);

		return 1 === $updated;
	}

	private function assertValidRequestType(string $requestType): void
	{
		if (!\in_array($requestType, [
			DsarRequest::TYPE_ACCESS,
			DsarRequest::TYPE_PORTABILITY,
			DsarRequest::TYPE_ERASURE,
		], true)) {
			throw new \InvalidArgumentException(sprintf('Invalid DSAR request type "%s".', $requestType));
		}
	}
}
