<?php

declare(strict_types=1);

namespace iikiti\Extension\BrandPortal\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'brand_portal_download_requests')]
#[ORM\UniqueConstraint(name: 'uniq_bp_dl_req_grant_hash', columns: ['grant_token_hash'])]
#[ORM\Index(name: 'idx_bp_dl_req_site_status', columns: ['site_id', 'status', 'created_at'])]
#[ORM\Index(name: 'idx_bp_dl_req_email', columns: ['requester_email'])]
class BrandDownloadRequest
{
	public const STATUS_PENDING = 'pending';
	public const STATUS_APPROVED = 'approved';
	public const STATUS_REJECTED = 'rejected';
	public const STATUS_FULFILLED = 'fulfilled';
	public const STATUS_EXPIRED = 'expired';

	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	/** @phpstan-ignore property.unusedType */
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'portal_id', type: Types::BIGINT, nullable: true)]
	private ?int $portalId = null;

	#[ORM\Column(name: 'share_link_id', type: Types::BIGINT, nullable: true)]
	private ?int $shareLinkId = null;

	#[ORM\Column(name: 'asset_id', type: Types::BIGINT, nullable: true)]
	private ?int $assetId = null;

	#[ORM\Column(name: 'collection_id', type: Types::BIGINT, nullable: true)]
	private ?int $collectionId = null;

	#[ORM\Column(name: 'preset_key', type: Types::STRING, length: 64)]
	private string $presetKey = 'original';

	#[ORM\Column(name: 'requester_name', type: Types::STRING, length: 160)]
	private string $requesterName;

	#[ORM\Column(name: 'requester_email', type: Types::STRING, length: 255)]
	private string $requesterEmail;

	#[ORM\Column(name: 'requester_company', type: Types::STRING, length: 160, nullable: true)]
	private ?string $requesterCompany = null;

	#[ORM\Column(name: 'usage_reason', type: Types::TEXT)]
	private string $usageReason;

	#[ORM\Column(name: 'status', type: Types::STRING, length: 24)]
	private string $status = self::STATUS_PENDING;

	#[ORM\Column(name: 'reviewed_by_user_id', type: Types::BIGINT, nullable: true)]
	private ?int $reviewedByUserId = null;

	#[ORM\Column(name: 'reviewed_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $reviewedAt = null;

	#[ORM\Column(name: 'review_notes', type: Types::TEXT, nullable: true)]
	private ?string $reviewNotes = null;

	#[ORM\Column(name: 'grant_token_hash', type: Types::STRING, length: 64, nullable: true)]
	private ?string $grantTokenHash = null;

	#[ORM\Column(name: 'grant_expires_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $grantExpiresAt = null;

	#[ORM\Column(name: 'grant_max_downloads', type: Types::INTEGER)]
	private int $grantMaxDownloads = 3;

	#[ORM\Column(name: 'grant_download_count', type: Types::INTEGER)]
	private int $grantDownloadCount = 0;

	#[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	public function __construct(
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
	) {
		$this->siteId = $siteId;
		$this->requesterName = mb_substr(trim($requesterName), 0, 160);
		$this->requesterEmail = mb_substr(strtolower(trim($requesterEmail)), 0, 255);
		$this->usageReason = mb_substr(trim($usageReason), 0, 2000);
		$this->presetKey = mb_substr(trim($presetKey), 0, 64);
		$this->assetId = $assetId;
		$this->collectionId = $collectionId;
		$this->portalId = $portalId;
		$this->shareLinkId = $shareLinkId;
		$this->requesterCompany = null !== $requesterCompany ? mb_substr(trim($requesterCompany), 0, 160) : null;
		$this->createdAt = new \DateTimeImmutable();
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getSiteId(): int
	{
		return $this->siteId;
	}

	public function getPortalId(): ?int
	{
		return $this->portalId;
	}

	public function getShareLinkId(): ?int
	{
		return $this->shareLinkId;
	}

	public function getAssetId(): ?int
	{
		return $this->assetId;
	}

	public function getCollectionId(): ?int
	{
		return $this->collectionId;
	}

	public function getPresetKey(): string
	{
		return $this->presetKey;
	}

	public function getRequesterName(): string
	{
		return $this->requesterName;
	}

	public function getRequesterEmail(): string
	{
		return $this->requesterEmail;
	}

	public function getRequesterCompany(): ?string
	{
		return $this->requesterCompany;
	}

	public function getUsageReason(): string
	{
		return $this->usageReason;
	}

	public function getStatus(): string
	{
		return $this->status;
	}

	public function approve(
		string $grantTokenHash,
		\DateTimeImmutable $grantExpiresAt,
		int $grantMaxDownloads,
		?int $reviewerId,
		?string $notes = null,
	): void {
		$this->status = self::STATUS_APPROVED;
		$this->grantTokenHash = $grantTokenHash;
		$this->grantExpiresAt = $grantExpiresAt;
		$this->grantMaxDownloads = max(1, $grantMaxDownloads);
		$this->reviewedByUserId = $reviewerId;
		$this->reviewedAt = new \DateTimeImmutable();
		$this->reviewNotes = $notes;
	}

	public function reject(?int $reviewerId, ?string $notes = null): void
	{
		$this->status = self::STATUS_REJECTED;
		$this->reviewedByUserId = $reviewerId;
		$this->reviewedAt = new \DateTimeImmutable();
		$this->reviewNotes = $notes;
	}

	public function getGrantTokenHash(): ?string
	{
		return $this->grantTokenHash;
	}

	public function getGrantExpiresAt(): ?\DateTimeImmutable
	{
		return $this->grantExpiresAt;
	}

	public function getGrantMaxDownloads(): int
	{
		return $this->grantMaxDownloads;
	}

	public function getGrantDownloadCount(): int
	{
		return $this->grantDownloadCount;
	}

	public function getReviewNotes(): ?string
	{
		return $this->reviewNotes;
	}

	public function getCreatedAt(): \DateTimeImmutable
	{
		return $this->createdAt;
	}

	/** @return array<string, mixed> */
	public function toAdminArray(): array
	{
		return [
			'id' => $this->id,
			'siteId' => $this->siteId,
			'portalId' => $this->portalId,
			'shareLinkId' => $this->shareLinkId,
			'assetId' => $this->assetId,
			'collectionId' => $this->collectionId,
			'presetKey' => $this->presetKey,
			'requesterName' => $this->requesterName,
			'requesterEmail' => $this->requesterEmail,
			'requesterCompany' => $this->requesterCompany,
			'usageReason' => $this->usageReason,
			'status' => $this->status,
			'reviewedByUserId' => $this->reviewedByUserId,
			'reviewedAt' => $this->reviewedAt?->format(\DateTimeInterface::ATOM),
			'reviewNotes' => $this->reviewNotes,
			'grantExpiresAt' => $this->grantExpiresAt?->format(\DateTimeInterface::ATOM),
			'grantMaxDownloads' => $this->grantMaxDownloads,
			'grantDownloadCount' => $this->grantDownloadCount,
			'createdAt' => $this->createdAt->format(\DateTimeInterface::ATOM),
		];
	}
}
