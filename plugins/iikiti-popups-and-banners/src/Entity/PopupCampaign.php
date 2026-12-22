<?php

declare(strict_types=1);

namespace iikiti\Extension\PopupsAndBanners\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\CMS\Content\Publishing\Attribute\PublishableObject;
use iikiti\CMS\Entity\Attribute\DbObjectDiscriminator;
use iikiti\CMS\Entity\DbObject;
use iikiti\Extension\PopupsAndBanners\Repository\PopupCampaignRepository;

#[ORM\Entity(repositoryClass: PopupCampaignRepository::class)]
#[ORM\Table(name: 'object_lookup')]
#[DbObjectDiscriminator('popup_campaign')]
#[PublishableObject(supportsUnpublish: true, publishOnCreate: false)]
class PopupCampaign extends DbObject
{
	public const string TYPE_ANNOUNCEMENT_BAR = 'announcement_bar';
	public const string TYPE_SLIDE_IN = 'slide_in';
	public const string TYPE_MODAL = 'modal';

	/** @var list<string> */
	public const array VALID_TYPES = [
		self::TYPE_ANNOUNCEMENT_BAR,
		self::TYPE_SLIDE_IN,
		self::TYPE_MODAL,
	];

	public const string PLACEMENT_TOP_BAR = 'top_bar';
	public const string PLACEMENT_BOTTOM_BAR = 'bottom_bar';
	public const string PLACEMENT_BOTTOM_RIGHT = 'bottom_right';
	public const string PLACEMENT_BOTTOM_LEFT = 'bottom_left';
	public const string PLACEMENT_TOP_RIGHT = 'top_right';
	public const string PLACEMENT_CENTER_MODAL = 'center_modal';

	/** @var list<string> */
	public const array VALID_PLACEMENTS = [
		self::PLACEMENT_TOP_BAR,
		self::PLACEMENT_BOTTOM_BAR,
		self::PLACEMENT_BOTTOM_RIGHT,
		self::PLACEMENT_BOTTOM_LEFT,
		self::PLACEMENT_TOP_RIGHT,
		self::PLACEMENT_CENTER_MODAL,
	];

	public const string PURPOSE_NECESSARY = 'necessary';
	public const string PURPOSE_PROMOTIONAL = 'promotional';

	/** @var list<string> */
	public const array VALID_PURPOSES = [
		self::PURPOSE_NECESSARY,
		self::PURPOSE_PROMOTIONAL,
	];

	#[ORM\Column(name: 'popup_slug', type: Types::STRING, length: 128, nullable: true)]
	private ?string $slug = null;

	#[ORM\Column(name: 'popup_type', type: Types::STRING, length: 32, nullable: true)]
	private ?string $popupType = self::TYPE_ANNOUNCEMENT_BAR;

	#[ORM\Column(name: 'popup_placement', type: Types::STRING, length: 32, nullable: true)]
	private ?string $placement = self::PLACEMENT_TOP_BAR;

	#[ORM\Column(name: 'popup_purpose', type: Types::STRING, length: 24, nullable: true)]
	private ?string $purpose = self::PURPOSE_PROMOTIONAL;

	#[ORM\Column(name: 'popup_priority', type: Types::INTEGER, nullable: true)]
	private ?int $priority = 100;

	/** @var array<string, mixed>|null */
	#[ORM\Column(name: 'popup_trigger_config', type: Types::JSON, nullable: true, options: ['jsonb' => true])]
	private ?array $triggerConfig = null;

	/** @var array<string, mixed>|null */
	#[ORM\Column(name: 'popup_targeting_rules', type: Types::JSON, nullable: true, options: ['jsonb' => true])]
	private ?array $targetingRules = null;

	/** @var array<string, mixed>|null */
	#[ORM\Column(name: 'popup_frequency_cap', type: Types::JSON, nullable: true, options: ['jsonb' => true])]
	private ?array $frequencyCap = null;

	/** @var array<string, mixed>|null */
	#[ORM\Column(name: 'popup_display_options', type: Types::JSON, nullable: true, options: ['jsonb' => true])]
	private ?array $displayOptions = null;

	#[ORM\Column(name: 'popup_experiment_id', type: Types::BIGINT, nullable: true)]
	private ?int $experimentId = null;

	#[ORM\Column(name: 'popup_pipeline_slug', type: Types::STRING, length: 128, nullable: true)]
	private ?string $pipelineSlug = null;

	#[ORM\Column(name: 'popup_start_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $startAt = null;

	#[ORM\Column(name: 'popup_end_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $endAt = null;

	public function getSlug(): string
	{
		return $this->slug ?? '';
	}

	public function setSlug(?string $slug): static
	{
		$this->slug = null !== $slug ? trim($slug) : null;

		return $this;
	}

	public function getPopupType(): string
	{
		return $this->popupType ?? self::TYPE_ANNOUNCEMENT_BAR;
	}

	public function setPopupType(string $popupType): static
	{
		if (!in_array($popupType, self::VALID_TYPES, true)) {
			throw new \InvalidArgumentException(sprintf('Invalid popup type "%s".', $popupType));
		}
		$this->popupType = $popupType;

		return $this;
	}

	public function getPlacement(): string
	{
		return $this->placement ?? self::PLACEMENT_TOP_BAR;
	}

	public function setPlacement(string $placement): static
	{
		if (!in_array($placement, self::VALID_PLACEMENTS, true)) {
			throw new \InvalidArgumentException(sprintf('Invalid popup placement "%s".', $placement));
		}
		$this->placement = $placement;

		return $this;
	}

	public function getPurpose(): string
	{
		return $this->purpose ?? self::PURPOSE_PROMOTIONAL;
	}

	public function setPurpose(string $purpose): static
	{
		if (!in_array($purpose, self::VALID_PURPOSES, true)) {
			throw new \InvalidArgumentException(sprintf('Invalid popup purpose "%s".', $purpose));
		}
		$this->purpose = $purpose;

		return $this;
	}

	public function getPriority(): int
	{
		return $this->priority ?? 100;
	}

	public function setPriority(int $priority): static
	{
		$this->priority = max(0, min(10000, $priority));

		return $this;
	}

	/** @return array<string, mixed> */
	public function getTriggerConfig(): array
	{
		return $this->triggerConfig ?? ['mode' => 'immediate'];
	}

	/** @param array<string, mixed>|null $triggerConfig */
	public function setTriggerConfig(?array $triggerConfig): static
	{
		$this->triggerConfig = $triggerConfig;

		return $this;
	}

	/** @return array<string, mixed> */
	public function getTargetingRules(): array
	{
		return $this->targetingRules ?? [];
	}

	/** @param array<string, mixed>|null $targetingRules */
	public function setTargetingRules(?array $targetingRules): static
	{
		$this->targetingRules = $targetingRules;

		return $this;
	}

	/** @return array<string, mixed> */
	public function getFrequencyCap(): array
	{
		return $this->frequencyCap ?? [
			'maxImpressions' => 0,
			'windowHours' => 24,
			'cooldownHoursAfterDismiss' => 24,
			'suppressAfterConversion' => true,
			'capScope' => 'site',
		];
	}

	/** @param array<string, mixed>|null $frequencyCap */
	public function setFrequencyCap(?array $frequencyCap): static
	{
		$this->frequencyCap = $frequencyCap;

		return $this;
	}

	/** @return array<string, mixed> */
	public function getDisplayOptions(): array
	{
		return $this->displayOptions ?? [
			'dismissible' => true,
			'closeOnBackdrop' => true,
			'closeOnEscape' => true,
			'sticky' => false,
			'pushBody' => false,
			'maxWidthPx' => self::TYPE_MODAL === $this->getPopupType() ? 560 : 380,
			'animation' => 'fade',
			'requireMarketingConsent' => self::PURPOSE_PROMOTIONAL === $this->getPurpose(),
		];
	}

	/** @param array<string, mixed>|null $displayOptions */
	public function setDisplayOptions(?array $displayOptions): static
	{
		$this->displayOptions = $displayOptions;

		return $this;
	}

	public function getExperimentId(): ?int
	{
		return $this->experimentId;
	}

	public function setExperimentId(?int $experimentId): static
	{
		$this->experimentId = $experimentId;

		return $this;
	}

	public function getPipelineSlug(): ?string
	{
		return $this->pipelineSlug;
	}

	public function setPipelineSlug(?string $pipelineSlug): static
	{
		$this->pipelineSlug = null !== $pipelineSlug && '' !== trim($pipelineSlug) ? trim($pipelineSlug) : null;

		return $this;
	}

	public function getStartAt(): ?\DateTimeImmutable
	{
		return $this->startAt;
	}

	public function setStartAt(?\DateTimeImmutable $startAt): static
	{
		$this->startAt = $startAt;

		return $this;
	}

	public function getEndAt(): ?\DateTimeImmutable
	{
		return $this->endAt;
	}

	public function setEndAt(?\DateTimeImmutable $endAt): static
	{
		$this->endAt = $endAt;

		return $this;
	}

	public function isWithinSchedule(?\DateTimeImmutable $now = null): bool
	{
		$ts = ($now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->getTimestamp();
		if (null !== $this->startAt && $this->startAt->getTimestamp() > $ts) {
			return false;
		}
		if (null !== $this->endAt && $this->endAt->getTimestamp() < $ts) {
			return false;
		}

		return true;
	}

	/** @return array<string, mixed> */
	public function getBlocks(): array
	{
		$raw = $this->getProperties()->get('blocks')?->getValue();

		return is_array($raw) ? $raw : ['main' => []];
	}

	/** @return array<string, mixed>|null */
	public function getBlocksDraft(): ?array
	{
		$raw = $this->getProperties()->get('blocks_draft')?->getValue();

		return is_array($raw) ? $raw : null;
	}

	public function getDraftVersion(): int
	{
		$raw = $this->getProperties()->get('draft_version')?->getValue();

		return is_numeric($raw) ? (int) $raw : 0;
	}

	public function getTitle(): string
	{
		$raw = $this->getProperties()->get('title')?->getValue();

		return is_string($raw) ? $raw : '';
	}

	public function requiresMarketingConsent(): bool
	{
		if (self::PURPOSE_NECESSARY === $this->getPurpose()) {
			return false;
		}
		$opts = $this->getDisplayOptions();

		return (bool) ($opts['requireMarketingConsent'] ?? true);
	}
}
