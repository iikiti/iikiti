<?php

declare(strict_types=1);

namespace iikiti\Extension\WebPush\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\Extension\WebPush\Repository\WebPushCampaignRepository;

#[ORM\Entity(repositoryClass: WebPushCampaignRepository::class)]
#[ORM\Table(name: 'web_push_campaigns')]
#[ORM\Index(name: 'idx_web_push_campaigns_status_scheduled', columns: ['status', 'scheduled_at'])]
#[ORM\Index(name: 'idx_web_push_campaigns_site_status_scheduled', columns: ['site_id', 'status', 'scheduled_at'])]
class WebPushCampaign
{
	public const string SOURCE_MANUAL = 'manual';
	public const string SOURCE_EDITORIAL_AUTO = 'editorial_auto';
	public const string SOURCE_PIPELINE = 'pipeline';

	public const string STATUS_DRAFT = 'draft';
	public const string STATUS_SCHEDULED = 'scheduled';
	public const string STATUS_QUEUED = 'queued';
	public const string STATUS_SENDING = 'sending';
	public const string STATUS_SENT = 'sent';
	public const string STATUS_CANCELLED = 'cancelled';
	public const string STATUS_FAILED = 'failed';

	#[ORM\Id]
	#[ORM\GeneratedValue(strategy: 'IDENTITY')]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'title', type: Types::STRING, length: 120)]
	private string $title;

	#[ORM\Column(name: 'body', type: Types::STRING, length: 300)]
	private string $body;

	#[ORM\Column(name: 'icon_url', type: Types::STRING, length: 512, nullable: true)]
	private ?string $iconUrl = null;

	#[ORM\Column(name: 'badge_url', type: Types::STRING, length: 512, nullable: true)]
	private ?string $badgeUrl = null;

	#[ORM\Column(name: 'image_url', type: Types::STRING, length: 512, nullable: true)]
	private ?string $imageUrl = null;

	#[ORM\Column(name: 'click_url', type: Types::STRING, length: 1024)]
	private string $clickUrl;

	/** @var list<array{action: string, title: string, url?: string}> */
	#[ORM\Column(name: 'actions_json', type: Types::JSON)]
	private array $actionsJson = [];

	#[ORM\Column(name: 'ttl_seconds', type: Types::INTEGER)]
	private int $ttlSeconds = 86400;

	#[ORM\Column(name: 'urgency', type: Types::STRING, length: 16)]
	private string $urgency = 'normal';

	#[ORM\Column(name: 'collapse_key', type: Types::STRING, length: 32, nullable: true)]
	private ?string $collapseKey = null;

	#[ORM\Column(name: 'consent_category', type: Types::STRING, length: 32)]
	private string $consentCategory = 'marketing';

	/** @var list<int> */
	#[ORM\Column(name: 'target_topic_ids', type: Types::JSON)]
	private array $targetTopicIds = [];

	/** @var array<string, mixed> */
	#[ORM\Column(name: 'segment_rules', type: Types::JSON)]
	private array $segmentRules = [];

	#[ORM\Column(name: 'source_type', type: Types::STRING, length: 24)]
	private string $sourceType = self::SOURCE_MANUAL;

	#[ORM\Column(name: 'source_object_id', type: Types::BIGINT, nullable: true)]
	private ?int $sourceObjectId = null;

	#[ORM\Column(name: 'status', type: Types::STRING, length: 16)]
	private string $status = self::STATUS_DRAFT;

	#[ORM\Column(name: 'scheduled_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $scheduledAt = null;

	#[ORM\Column(name: 'started_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $startedAt = null;

	#[ORM\Column(name: 'fanout_completed_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $fanoutCompletedAt = null;

	#[ORM\Column(name: 'completed_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $completedAt = null;

	#[ORM\Column(name: 'total_targeted', type: Types::INTEGER)]
	private int $totalTargeted = 0;

	#[ORM\Column(name: 'sent_count', type: Types::INTEGER)]
	private int $sentCount = 0;

	#[ORM\Column(name: 'failed_count', type: Types::INTEGER)]
	private int $failedCount = 0;

	#[ORM\Column(name: 'expired_count', type: Types::INTEGER)]
	private int $expiredCount = 0;

	#[ORM\Column(name: 'click_count', type: Types::INTEGER)]
	private int $clickCount = 0;

	#[ORM\Column(name: 'created_by', type: Types::BIGINT, nullable: true)]
	private ?int $createdBy = null;

	#[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	#[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $updatedAt;

	public function __construct(int $siteId, string $title, string $body, string $clickUrl)
	{
		$this->siteId = $siteId;
		$this->title = $title;
		$this->body = $body;
		$this->clickUrl = $clickUrl;
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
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

	public function getTitle(): string
	{
		return $this->title;
	}

	public function setTitle(string $title): static
	{
		$this->title = $title;

		return $this;
	}

	public function getBody(): string
	{
		return $this->body;
	}

	public function setBody(string $body): static
	{
		$this->body = $body;

		return $this;
	}

	public function getIconUrl(): ?string
	{
		return $this->iconUrl;
	}

	public function setIconUrl(?string $iconUrl): static
	{
		$this->iconUrl = $iconUrl;

		return $this;
	}

	public function getBadgeUrl(): ?string
	{
		return $this->badgeUrl;
	}

	public function setBadgeUrl(?string $badgeUrl): static
	{
		$this->badgeUrl = $badgeUrl;

		return $this;
	}

	public function getImageUrl(): ?string
	{
		return $this->imageUrl;
	}

	public function setImageUrl(?string $imageUrl): static
	{
		$this->imageUrl = $imageUrl;

		return $this;
	}

	public function getClickUrl(): string
	{
		return $this->clickUrl;
	}

	public function setClickUrl(string $clickUrl): static
	{
		$this->clickUrl = $clickUrl;

		return $this;
	}

	/** @return list<array{action: string, title: string, url?: string}> */
	public function getActionsJson(): array
	{
		return $this->actionsJson;
	}

	/** @param list<array{action: string, title: string, url?: string}> $actionsJson */
	public function setActionsJson(array $actionsJson): static
	{
		$this->actionsJson = $actionsJson;

		return $this;
	}

	public function getTtlSeconds(): int
	{
		return $this->ttlSeconds;
	}

	public function setTtlSeconds(int $ttlSeconds): static
	{
		$this->ttlSeconds = max(60, min(2419200, $ttlSeconds));

		return $this;
	}

	public function getUrgency(): string
	{
		return $this->urgency;
	}

	public function setUrgency(string $urgency): static
	{
		$this->urgency = in_array($urgency, ['very-low', 'low', 'normal', 'high'], true) ? $urgency : 'normal';

		return $this;
	}

	public function getCollapseKey(): ?string
	{
		return $this->collapseKey;
	}

	public function setCollapseKey(?string $collapseKey): static
	{
		$this->collapseKey = $collapseKey;

		return $this;
	}

	public function getConsentCategory(): string
	{
		return $this->consentCategory;
	}

	public function setConsentCategory(string $consentCategory): static
	{
		$this->consentCategory = $consentCategory;

		return $this;
	}

	/** @return list<int> */
	public function getTargetTopicIds(): array
	{
		return $this->targetTopicIds;
	}

	/** @param list<int> $targetTopicIds */
	public function setTargetTopicIds(array $targetTopicIds): static
	{
		$this->targetTopicIds = array_values(array_unique(array_map('intval', $targetTopicIds)));

		return $this;
	}

	/** @return array<string, mixed> */
	public function getSegmentRules(): array
	{
		return $this->segmentRules;
	}

	/** @param array<string, mixed> $segmentRules */
	public function setSegmentRules(array $segmentRules): static
	{
		$this->segmentRules = $segmentRules;

		return $this;
	}

	public function getSourceType(): string
	{
		return $this->sourceType;
	}

	public function setSourceType(string $sourceType): static
	{
		$this->sourceType = $sourceType;

		return $this;
	}

	public function getSourceObjectId(): ?int
	{
		return $this->sourceObjectId;
	}

	public function setSourceObjectId(?int $sourceObjectId): static
	{
		$this->sourceObjectId = $sourceObjectId;

		return $this;
	}

	public function getStatus(): string
	{
		return $this->status;
	}

	public function setStatus(string $status): static
	{
		$this->status = $status;

		return $this;
	}

	public function getScheduledAt(): ?\DateTimeImmutable
	{
		return $this->scheduledAt;
	}

	public function setScheduledAt(?\DateTimeImmutable $scheduledAt): static
	{
		$this->scheduledAt = $scheduledAt;

		return $this;
	}

	public function getStartedAt(): ?\DateTimeImmutable
	{
		return $this->startedAt;
	}

	public function getFanoutCompletedAt(): ?\DateTimeImmutable
	{
		return $this->fanoutCompletedAt;
	}

	public function getCompletedAt(): ?\DateTimeImmutable
	{
		return $this->completedAt;
	}

	public function getTotalTargeted(): int
	{
		return $this->totalTargeted;
	}

	public function getSentCount(): int
	{
		return $this->sentCount;
	}

	public function getFailedCount(): int
	{
		return $this->failedCount;
	}

	public function getExpiredCount(): int
	{
		return $this->expiredCount;
	}

	public function getClickCount(): int
	{
		return $this->clickCount;
	}

	public function getCreatedBy(): ?int
	{
		return $this->createdBy;
	}

	public function setCreatedBy(?int $createdBy): static
	{
		$this->createdBy = $createdBy;

		return $this;
	}

	public function getCreatedAt(): \DateTimeImmutable
	{
		return $this->createdAt;
	}

	public function getUpdatedAt(): \DateTimeImmutable
	{
		return $this->updatedAt;
	}

	public function touch(): void
	{
		$this->updatedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
	}

	/** @return array<string, mixed> */
	public function toArray(): array
	{
		return [
			'id' => $this->id,
			'siteId' => $this->siteId,
			'title' => $this->title,
			'body' => $this->body,
			'iconUrl' => $this->iconUrl,
			'badgeUrl' => $this->badgeUrl,
			'imageUrl' => $this->imageUrl,
			'clickUrl' => $this->clickUrl,
			'actions' => $this->actionsJson,
			'ttlSeconds' => $this->ttlSeconds,
			'urgency' => $this->urgency,
			'collapseKey' => $this->collapseKey,
			'consentCategory' => $this->consentCategory,
			'targetTopicIds' => $this->targetTopicIds,
			'segmentRules' => $this->segmentRules,
			'sourceType' => $this->sourceType,
			'sourceObjectId' => $this->sourceObjectId,
			'status' => $this->status,
			'scheduledAt' => $this->scheduledAt?->format(\DateTimeInterface::ATOM),
			'startedAt' => $this->startedAt?->format(\DateTimeInterface::ATOM),
			'fanoutCompletedAt' => $this->fanoutCompletedAt?->format(\DateTimeInterface::ATOM),
			'completedAt' => $this->completedAt?->format(\DateTimeInterface::ATOM),
			'totalTargeted' => $this->totalTargeted,
			'sentCount' => $this->sentCount,
			'failedCount' => $this->failedCount,
			'expiredCount' => $this->expiredCount,
			'clickCount' => $this->clickCount,
			'createdBy' => $this->createdBy,
			'createdAt' => $this->createdAt->format(\DateTimeInterface::ATOM),
			'updatedAt' => $this->updatedAt->format(\DateTimeInterface::ATOM),
		];
	}
}
