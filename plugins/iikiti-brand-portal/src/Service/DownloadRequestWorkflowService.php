<?php

declare(strict_types=1);

namespace iikiti\Extension\BrandPortal\Service;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Mail\EmailSenderInterface;
use iikiti\CMS\Mail\OutboundEmail;
use iikiti\Extension\BrandPortal\Entity\BrandDownloadRequest;
use iikiti\Extension\BrandPortal\Mail\BrandPortalEmailSenderProvider;
use Symfony\Component\Mime\Address;

/**
 * Manages anonymous partner download requests, admin notifications, approval
 * grant token minting, strict pending-state transition guards, and atomic
 * fulfillment counting.
 */
final readonly class DownloadRequestWorkflowService
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
		private EmailSenderInterface $emailSender,
		private AuditRecorder $audit,
	) {
	}

	public function createRequest(
		int $siteId,
		string $requesterName,
		string $requesterEmail,
		string $usageReason,
		string $presetKey = 'original',
		?int $assetId = null,
		?int $collectionId = null,
		?int $portalId = null,
		?int $shareLinkId = null,
		?string $requesterCompany = null,
		?string $adminNotifyEmail = null,
	): BrandDownloadRequest {
		$req = new BrandDownloadRequest(
			siteId: $siteId,
			requesterName: $requesterName,
			requesterEmail: $requesterEmail,
			usageReason: $usageReason,
			presetKey: $presetKey,
			assetId: $assetId,
			collectionId: $collectionId,
			portalId: $portalId,
			shareLinkId: $shareLinkId,
			requesterCompany: $requesterCompany,
		);
		$this->entityManager->persist($req);
		$this->entityManager->flush();

		if (null !== $adminNotifyEmail && '' !== trim($adminNotifyEmail)) {
			try {
				$this->emailSender->send(new OutboundEmail(
					senderKey: BrandPortalEmailSenderProvider::SENDER_REQUEST_ADMIN,
					siteId: $siteId,
					recipients: [new Address(trim($adminNotifyEmail))],
					context: [
						'requesterName' => $req->getRequesterName(),
						'requesterEmail' => $req->getRequesterEmail(),
						'usageReason' => $req->getUsageReason(),
						'presetKey' => $req->getPresetKey(),
					],
				));
			} catch (\Throwable) {
				// Request persistence must succeed even if outbound mail is unavailable.
			}
		}

		return $req;
	}

	/**
	 * @return array{request: BrandDownloadRequest, rawGrantToken: string}
	 */
	public function approve(
		BrandDownloadRequest $req,
		?int $reviewerId,
		string $baseUrl,
		int $ttlHours = 72,
		int $maxDownloads = 3,
		?string $notes = null,
	): array {
		if (BrandDownloadRequest::STATUS_PENDING !== $req->getStatus()) {
			throw new \DomainException(sprintf('Download request #%d is already %s.', $req->getId() ?? 0, $req->getStatus()));
		}

		$rawGrantToken = ShareLinkAccessService::generateToken();
		$grantHash = ShareLinkAccessService::hashToken($rawGrantToken);
		$expiresAt = new \DateTimeImmutable()->modify(sprintf('+%d hours', max(1, min(720, $ttlHours))));

		$req->approve($grantHash, $expiresAt, $maxDownloads, $reviewerId, $notes);
		$this->entityManager->flush();

		$downloadUrl = rtrim($baseUrl, '/').'/api/public/brand-portal/grants/'.urlencode($rawGrantToken).'/download';
		try {
			$this->emailSender->send(new OutboundEmail(
				senderKey: BrandPortalEmailSenderProvider::SENDER_REQUEST_APPROVED,
				siteId: $req->getSiteId(),
				recipients: [new Address($req->getRequesterEmail(), $req->getRequesterName())],
				context: [
					'requesterName' => $req->getRequesterName(),
					'downloadUrl' => $downloadUrl,
					'expiresAt' => $expiresAt->format('Y-m-d H:i T'),
					'maxDownloads' => $req->getGrantMaxDownloads(),
				],
			));
		} catch (\Throwable) {
			// Best-effort email; admin still gets status update.
		}

		$this->audit->record(
			summary: sprintf('Approved Brand Portal download request #%d for %s', $req->getId() ?? 0, $req->getRequesterEmail()),
			action: 'brand_download_approve',
			objectType: 'brand_portal_download_request',
			objectId: $req->getId(),
			siteId: $req->getSiteId(),
		);

		return [
			'request' => $req,
			'rawGrantToken' => $rawGrantToken,
		];
	}

	public function reject(BrandDownloadRequest $req, ?int $reviewerId, ?string $notes = null): BrandDownloadRequest
	{
		if (BrandDownloadRequest::STATUS_PENDING !== $req->getStatus()) {
			throw new \DomainException(sprintf('Download request #%d is already %s.', $req->getId() ?? 0, $req->getStatus()));
		}

		$req->reject($reviewerId, $notes);
		$this->entityManager->flush();

		try {
			$this->emailSender->send(new OutboundEmail(
				senderKey: BrandPortalEmailSenderProvider::SENDER_REQUEST_REJECTED,
				siteId: $req->getSiteId(),
				recipients: [new Address($req->getRequesterEmail(), $req->getRequesterName())],
				context: [
					'requesterName' => $req->getRequesterName(),
					'reviewNotes' => $notes ?? '',
				],
			));
		} catch (\Throwable) {
			// Best-effort email.
		}

		$this->audit->record(
			summary: sprintf('Rejected Brand Portal download request #%d for %s', $req->getId() ?? 0, $req->getRequesterEmail()),
			action: 'brand_download_reject',
			objectType: 'brand_portal_download_request',
			objectId: $req->getId(),
			siteId: $req->getSiteId(),
		);

		return $req;
	}

	public function findAndConsumeGrant(string $rawGrantToken, int $siteId): ?BrandDownloadRequest
	{
		$hash = ShareLinkAccessService::hashToken($rawGrantToken);
		$req = $this->entityManager->getRepository(BrandDownloadRequest::class)->findOneBy([
			'grantTokenHash' => $hash,
			'siteId' => $siteId,
			'status' => BrandDownloadRequest::STATUS_APPROVED,
		]);

		if (!$req instanceof BrandDownloadRequest || null === $req->getId()) {
			return null;
		}
		$expiresAt = $req->getGrantExpiresAt();
		if (null === $expiresAt || $expiresAt <= new \DateTimeImmutable()) {
			return null;
		}

		$table = $this->tableNames->resolve('brand_portal_download_requests');
		$affected = $this->connection->executeStatement(
			sprintf('UPDATE %s SET grant_download_count = grant_download_count + 1 WHERE id = :id AND grant_download_count < grant_max_downloads', $table),
			['id' => $req->getId()],
		);

		return $affected > 0 ? $req : null;
	}
}
