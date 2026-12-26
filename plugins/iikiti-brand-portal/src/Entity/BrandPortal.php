<?php

declare(strict_types=1);

namespace iikiti\Extension\BrandPortal\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'brand_portals')]
#[ORM\UniqueConstraint(name: 'uniq_brand_portals_site_slug', columns: ['site_id', 'slug'])]
#[ORM\Index(name: 'idx_brand_portals_site_enabled', columns: ['site_id', 'enabled'])]
class BrandPortal
{
	public const ACCESS_PUBLIC = 'public';
	public const ACCESS_PASSCODE = 'passcode';

	/** @var list<array{key: string, label: string, maxWidth: int, maxHeight: int, format: string, quality: int}> */
	public const DEFAULT_PRESETS = [
		['key' => 'web_png_1200', 'label' => 'Web PNG (1200px)', 'maxWidth' => 1200, 'maxHeight' => 1200, 'format' => 'png', 'quality' => 90],
		['key' => 'web_webp_1200', 'label' => 'Web WebP (1200px)', 'maxWidth' => 1200, 'maxHeight' => 1200, 'format' => 'webp', 'quality' => 86],
		['key' => 'social_square_1080', 'label' => 'Social Square (1080px)', 'maxWidth' => 1080, 'maxHeight' => 1080, 'format' => 'jpg', 'quality' => 88],
		['key' => 'print_hires_3000', 'label' => 'Print Hi-Res (3000px)', 'maxWidth' => 3000, 'maxHeight' => 3000, 'format' => 'png', 'quality' => 95],
		['key' => 'original', 'label' => 'Original File', 'maxWidth' => 4096, 'maxHeight' => 4096, 'format' => 'original', 'quality' => 95],
	];

	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	/** @phpstan-ignore property.unusedType */
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'slug', type: Types::STRING, length: 120)]
	private string $slug;

	#[ORM\Column(name: 'title', type: Types::STRING, length: 200)]
	private string $title;

	#[ORM\Column(name: 'description', type: Types::TEXT, nullable: true)]
	private ?string $description = null;

	#[ORM\Column(name: 'enabled', type: Types::BOOLEAN)]
	private bool $enabled = true;

	#[ORM\Column(name: 'access_mode', type: Types::STRING, length: 16)]
	private string $accessMode = self::ACCESS_PUBLIC;

	#[ORM\Column(name: 'passcode_hash', type: Types::STRING, length: 255, nullable: true)]
	private ?string $passcodeHash = null;

	#[ORM\Column(name: 'sync_design_tokens', type: Types::BOOLEAN)]
	private bool $syncDesignTokens = true;

	/** @var array<string, mixed>|null */
	#[ORM\Column(name: 'manual_tokens_override', type: Types::JSON, nullable: true)]
	private ?array $manualTokensOverride = null;

	/** @var list<array{assetId: int, label: string, usageNote?: string, backgroundHint?: string}> */
	#[ORM\Column(name: 'logo_assets', type: Types::JSON)]
	private array $logoAssets = [];

	/** @var list<int> */
	#[ORM\Column(name: 'featured_collection_ids', type: Types::JSON)]
	private array $featuredCollectionIds = [];

	#[ORM\Column(name: 'guidelines_markdown', type: Types::TEXT, nullable: true)]
	private ?string $guidelinesMarkdown = null;

	/** @var list<array{key: string, label: string, maxWidth: int, maxHeight: int, format: string, quality: int}> */
	#[ORM\Column(name: 'preset_sizes', type: Types::JSON)]
	private array $presetSizes = self::DEFAULT_PRESETS;

	#[ORM\Column(name: 'require_download_approval', type: Types::BOOLEAN)]
	private bool $requireDownloadApproval = false;

	#[ORM\Column(name: 'watermark_previews', type: Types::BOOLEAN)]
	private bool $watermarkPreviews = false;

	/** @var array<string, mixed> */
	#[ORM\Column(name: 'watermark_config', type: Types::JSON)]
	private array $watermarkConfig = [];

	#[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	#[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $updatedAt;

	public function __construct(int $siteId, string $slug, string $title)
	{
		$now = new \DateTimeImmutable();
		$this->siteId = $siteId;
		$this->slug = self::normalizeSlug($slug);
		$this->title = trim($title);
		$this->createdAt = $now;
		$this->updatedAt = $now;
	}

	public static function normalizeSlug(string $slug): string
	{
		$clean = strtolower(trim($slug));
		$clean = (string) preg_replace('/[^a-z0-9-]+/', '-', $clean);

		return trim($clean, '-');
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getSiteId(): int
	{
		return $this->siteId;
	}

	public function getSlug(): string
	{
		return $this->slug;
	}

	public function setSlug(string $slug): void
	{
		$this->slug = self::normalizeSlug($slug);
		$this->touch();
	}

	public function getTitle(): string
	{
		return $this->title;
	}

	public function setTitle(string $title): void
	{
		$this->title = trim($title);
		$this->touch();
	}

	public function getDescription(): ?string
	{
		return $this->description;
	}

	public function setDescription(?string $description): void
	{
		$this->description = null !== $description ? trim($description) : null;
		$this->touch();
	}

	public function isEnabled(): bool
	{
		return $this->enabled;
	}

	public function setEnabled(bool $enabled): void
	{
		$this->enabled = $enabled;
		$this->touch();
	}

	public function getAccessMode(): string
	{
		return $this->accessMode;
	}

	public function setAccessMode(string $accessMode): void
	{
		$this->accessMode = in_array($accessMode, [self::ACCESS_PUBLIC, self::ACCESS_PASSCODE], true) ?
			$accessMode :
			self::ACCESS_PUBLIC;
		$this->touch();
	}

	public function getPasscodeHash(): ?string
	{
		return $this->passcodeHash;
	}

	public function setPasscodeHash(?string $passcodeHash): void
	{
		$this->passcodeHash = $passcodeHash;
		$this->touch();
	}

	public function requiresPasscode(): bool
	{
		return self::ACCESS_PASSCODE === $this->accessMode && null !== $this->passcodeHash && '' !== $this->passcodeHash;
	}

	public function isSyncDesignTokens(): bool
	{
		return $this->syncDesignTokens;
	}

	public function setSyncDesignTokens(bool $syncDesignTokens): void
	{
		$this->syncDesignTokens = $syncDesignTokens;
		$this->touch();
	}

	/** @return array<string, mixed>|null */
	public function getManualTokensOverride(): ?array
	{
		return $this->manualTokensOverride;
	}

	/** @param array<string, mixed>|null $manualTokensOverride */
	public function setManualTokensOverride(?array $manualTokensOverride): void
	{
		$this->manualTokensOverride = $manualTokensOverride;
		$this->touch();
	}

	/** @return list<array{assetId: int, label: string, usageNote?: string, backgroundHint?: string}> */
	public function getLogoAssets(): array
	{
		return $this->logoAssets;
	}

	/** @param list<array{assetId: int, label: string, usageNote?: string, backgroundHint?: string}> $logoAssets */
	public function setLogoAssets(array $logoAssets): void
	{
		$this->logoAssets = $logoAssets;
		$this->touch();
	}

	/** @return list<int> */
	public function getFeaturedCollectionIds(): array
	{
		return $this->featuredCollectionIds;
	}

	/** @param list<int> $featuredCollectionIds */
	public function setFeaturedCollectionIds(array $featuredCollectionIds): void
	{
		$this->featuredCollectionIds = array_values(array_unique(array_map('intval', $featuredCollectionIds)));
		$this->touch();
	}

	public function getGuidelinesMarkdown(): ?string
	{
		return $this->guidelinesMarkdown;
	}

	public function setGuidelinesMarkdown(?string $guidelinesMarkdown): void
	{
		$this->guidelinesMarkdown = $guidelinesMarkdown;
		$this->touch();
	}

	/** @return list<array{key: string, label: string, maxWidth: int, maxHeight: int, format: string, quality: int}> */
	public function getPresetSizes(): array
	{
		return [] !== $this->presetSizes ? $this->presetSizes : self::DEFAULT_PRESETS;
	}

	/** @param list<array{key: string, label: string, maxWidth: int, maxHeight: int, format: string, quality: int}> $presetSizes */
	public function setPresetSizes(array $presetSizes): void
	{
		$this->presetSizes = $presetSizes;
		$this->touch();
	}

	public function isRequireDownloadApproval(): bool
	{
		return $this->requireDownloadApproval;
	}

	public function setRequireDownloadApproval(bool $requireDownloadApproval): void
	{
		$this->requireDownloadApproval = $requireDownloadApproval;
		$this->touch();
	}

	public function isWatermarkPreviews(): bool
	{
		return $this->watermarkPreviews;
	}

	public function setWatermarkPreviews(bool $watermarkPreviews): void
	{
		$this->watermarkPreviews = $watermarkPreviews;
		$this->touch();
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
		$this->touch();
	}

	public function getCreatedAt(): \DateTimeImmutable
	{
		return $this->createdAt;
	}

	public function getUpdatedAt(): \DateTimeImmutable
	{
		return $this->updatedAt;
	}

	private function touch(): void
	{
		$this->updatedAt = new \DateTimeImmutable();
	}

	/**
	 * Admin-safe serialization (never exposes `passcodeHash`).
	 *
	 * @return array<string, mixed>
	 */
	public function toAdminArray(): array
	{
		return [
			'id' => $this->id,
			'siteId' => $this->siteId,
			'slug' => $this->slug,
			'title' => $this->title,
			'description' => $this->description,
			'enabled' => $this->enabled,
			'accessMode' => $this->accessMode,
			'hasPasscode' => null !== $this->passcodeHash && '' !== $this->passcodeHash,
			'syncDesignTokens' => $this->syncDesignTokens,
			'manualTokensOverride' => $this->manualTokensOverride,
			'logoAssets' => $this->logoAssets,
			'featuredCollectionIds' => $this->featuredCollectionIds,
			'guidelinesMarkdown' => $this->guidelinesMarkdown,
			'presetSizes' => $this->getPresetSizes(),
			'requireDownloadApproval' => $this->requireDownloadApproval,
			'watermarkPreviews' => $this->watermarkPreviews,
			'watermarkConfig' => $this->watermarkConfig,
			'createdAt' => $this->createdAt->format(\DateTimeInterface::ATOM),
			'updatedAt' => $this->updatedAt->format(\DateTimeInterface::ATOM),
		];
	}
}
