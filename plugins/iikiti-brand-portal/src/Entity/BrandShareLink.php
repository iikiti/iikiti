<?php

declare(strict_types=1);

namespace iikiti\Extension\BrandPortal\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'brand_portal_share_links')]
#[ORM\UniqueConstraint(name: 'uniq_bp_share_links_token_hash', columns: ['token_hash'])]
#[ORM\Index(name: 'idx_bp_share_links_site_state', columns: ['site_id', 'revoked_at', 'expires_at'])]
#[ORM\Index(name: 'idx_bp_share_links_collection', columns: ['collection_id'])]
class BrandShareLink
{
	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	/** @phpstan-ignore property.unusedType */
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'portal_id', type: Types::BIGINT, nullable: true)]
	private ?int $portalId = null;

	#[ORM\Column(name: 'collection_id', type: Types::BIGINT)]
	private int $collectionId;

	#[ORM\Column(name: 'label', type: Types::STRING, length: 200)]
	private string $label;

	#[ORM\Column(name: 'token_hash', type: Types::STRING, length: 64)]
	private string $tokenHash;

	#[ORM\Column(name: 'token_prefix', type: Types::STRING, length: 8)]
	private string $tokenPrefix;

	#[ORM\Column(name: 'passcode_hash', type: Types::STRING, length: 255, nullable: true)]
	private ?string $passcodeHash = null;

	#[ORM\Column(name: 'expires_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $expiresAt;

	#[ORM\Column(name: 'revoked_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $revokedAt = null;

	#[ORM\Column(name: 'max_views', type: Types::INTEGER, nullable: true)]
	private ?int $maxViews = null;

	#[ORM\Column(name: 'view_count', type: Types::INTEGER)]
	private int $viewCount = 0;

	#[ORM\Column(name: 'max_downloads', type: Types::INTEGER, nullable: true)]
	private ?int $maxDownloads = null;

	#[ORM\Column(name: 'download_count', type: Types::INTEGER)]
	private int $downloadCount = 0;

	#[ORM\Column(name: 'watermark_enabled', type: Types::BOOLEAN)]
	private bool $watermarkEnabled = false;

	/** @var array<string, mixed> */
	#[ORM\Column(name: 'watermark_config', type: Types::JSON)]
	private array $watermarkConfig = [];

	#[ORM\Column(name: 'allow_downloads', type: Types::BOOLEAN)]
	private bool $allowDownloads = true;

	#[ORM\Column(name: 'require_download_approval', type: Types::BOOLEAN)]
	private bool $requireDownloadApproval = false;

	/** @var list<string> */
	#[ORM\Column(name: 'allowed_preset_keys', type: Types::JSON)]
	private array $allowedPresetKeys = ['web_png_1200', 'web_webp_1200', 'original'];

	#[ORM\Column(name: 'created_by_user_id', type: Types::BIGINT, nullable: true)]
	private ?int $createdByUserId = null;

	#[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	#[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $updatedAt;

	public function __construct(
		int $siteId,
		int $collectionId,
		string $label,
		string $tokenHash,
		string $tokenPrefix,
		\DateTimeImmutable $expiresAt,
		?int $createdByUserId = null,
	) {
		$now = new \DateTimeImmutable();
		$this->siteId = $siteId;
		$this->collectionId = $collectionId;
		$this->label = trim($label);
		$this->tokenHash = $tokenHash;
		$this->tokenPrefix = substr($tokenPrefix, 0, 8);
		$this->expiresAt = $expiresAt;
		$this->createdByUserId = $createdByUserId;
		$this->createdAt = $now;
		$this->updatedAt = $now;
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

	public function setPortalId(?int $portalId): void
	{
		$this->portalId = $portalId;
		$this->updatedAt = new \DateTimeImmutable();
	}

	public function getCollectionId(): int
	{
		return $this->collectionId;
	}

	public function getLabel(): string
	{
		return $this->label;
	}

	public function setLabel(string $label): void
	{
		$this->label = trim($label);
		$this->updatedAt = new \DateTimeImmutable();
	}

	public function getTokenHash(): string
	{
		return $this->tokenHash;
	}

	public function getTokenPrefix(): string
	{
		return $this->tokenPrefix;
	}

	public function getPasscodeHash(): ?string
	{
		return $this->passcodeHash;
	}

	public function setPasscodeHash(?string $passcodeHash): void
	{
		$this->passcodeHash = $passcodeHash;
		$this->updatedAt = new \DateTimeImmutable();
	}

	public function requiresPasscode(): bool
	{
		return null !== $this->passcodeHash && '' !== $this->passcodeHash;
	}

	public function getExpiresAt(): \DateTimeImmutable
	{
		return $this->expiresAt;
	}

	public function setExpiresAt(\DateTimeImmutable $expiresAt): void
	{
		$this->expiresAt = $expiresAt;
		$this->updatedAt = new \DateTimeImmutable();
	}

	public function getRevokedAt(): ?\DateTimeImmutable
	{
		return $this->revokedAt;
	}

	public function revoke(): void
	{
		$this->revokedAt = new \DateTimeImmutable();
		$this->updatedAt = $this->revokedAt;
	}

	public function isExpired(?\DateTimeImmutable $now = null): bool
	{
		return $this->expiresAt <= ($now ?? new \DateTimeImmutable());
	}

	public function isRevoked(): bool
	{
		return null !== $this->revokedAt;
	}

	public function getMaxViews(): ?int
	{
		return $this->maxViews;
	}

	public function setMaxViews(?int $maxViews): void
	{
		$this->maxViews = $maxViews;
		$this->updatedAt = new \DateTimeImmutable();
	}

	public function getViewCount(): int
	{
		return $this->viewCount;
	}

	public function getMaxDownloads(): ?int
	{
		return $this->maxDownloads;
	}

	public function setMaxDownloads(?int $maxDownloads): void
	{
		$this->maxDownloads = $maxDownloads;
		$this->updatedAt = new \DateTimeImmutable();
	}

	public function getDownloadCount(): int
	{
		return $this->downloadCount;
	}

	public function isWatermarkEnabled(): bool
	{
		return $this->watermarkEnabled;
	}

	public function setWatermarkEnabled(bool $watermarkEnabled): void
	{
		$this->watermarkEnabled = $watermarkEnabled;
		$this->updatedAt = new \DateTimeImmutable();
	}

	/** @return array<string, mixed> */
	public function getWatermarkConfig(): array
	{
		return $this->watermarkConfig;
	}

	/** @param array<string, mixed> $watermarkConfig */
	public function setWatermarkConfig(array $watermarkConfig): void
	{
		$this->watermarkConfig = $watermarkConfig;
		$this->updatedAt = new \DateTimeImmutable();
	}

	public function isAllowDownloads(): bool
	{
		return $this->allowDownloads;
	}

	public function setAllowDownloads(bool $allowDownloads): void
	{
		$this->allowDownloads = $allowDownloads;
		$this->updatedAt = new \DateTimeImmutable();
	}

	public function isRequireDownloadApproval(): bool
	{
		return $this->requireDownloadApproval;
	}

	public function setRequireDownloadApproval(bool $requireDownloadApproval): void
	{
		$this->requireDownloadApproval = $requireDownloadApproval;
		$this->updatedAt = new \DateTimeImmutable();
	}

	/** @return list<string> */
	public function getAllowedPresetKeys(): array
	{
		return $this->allowedPresetKeys;
	}

	/** @param list<string> $allowedPresetKeys */
	public function setAllowedPresetKeys(array $allowedPresetKeys): void
	{
		$this->allowedPresetKeys = array_values(array_unique(array_filter($allowedPresetKeys, 'is_string')));
		$this->updatedAt = new \DateTimeImmutable();
	}

	public function getCreatedByUserId(): ?int
	{
		return $this->createdByUserId;
	}

	public function getCreatedAt(): \DateTimeImmutable
	{
		return $this->createdAt;
	}

	public function getUpdatedAt(): \DateTimeImmutable
	{
		return $this->updatedAt;
	}

	/** @return array<string, mixed> */
	public function toAdminArray(): array
	{
		return [
			'id' => $this->id,
			'siteId' => $this->siteId,
			'portalId' => $this->portalId,
			'collectionId' => $this->collectionId,
			'label' => $this->label,
			'tokenPrefix' => $this->tokenPrefix,
			'hasPasscode' => $this->requiresPasscode(),
			'expiresAt' => $this->expiresAt->format(\DateTimeInterface::ATOM),
			'revokedAt' => $this->revokedAt?->format(\DateTimeInterface::ATOM),
			'maxViews' => $this->maxViews,
			'viewCount' => $this->viewCount,
			'maxDownloads' => $this->maxDownloads,
			'downloadCount' => $this->downloadCount,
			'watermarkEnabled' => $this->watermarkEnabled,
			'watermarkConfig' => $this->watermarkConfig,
			'allowDownloads' => $this->allowDownloads,
			'requireDownloadApproval' => $this->requireDownloadApproval,
			'allowedPresetKeys' => $this->allowedPresetKeys,
			'createdAt' => $this->createdAt->format(\DateTimeInterface::ATOM),
		];
	}
}
