<?php

declare(strict_types=1);

namespace iikiti\CMS\Entity\Content;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\CMS\Entity\Workflow\WorkflowDefinition;
use iikiti\CMS\Entity\Workflow\WorkflowInstance;
use iikiti\CMS\Repository\Content\ContentPublishingStateRepository;

#[ORM\Entity(repositoryClass: ContentPublishingStateRepository::class)]
#[ORM\Table(name: 'content_publishing_states')]
#[ORM\Index(name: 'idx_cps_site_type_live', columns: ['site_id', 'object_type', 'is_live'])]
class ContentPublishingState
{
	#[ORM\Id]
	#[ORM\Column(name: 'object_id', type: Types::BIGINT)]
	private int|string $objectId;

	#[ORM\Column(name: 'object_type', type: Types::STRING, length: 64)]
	private string $objectType;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int|string $siteId;

	#[ORM\ManyToOne(targetEntity: WorkflowDefinition::class)]
	#[ORM\JoinColumn(name: 'workflow_definition_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
	private ?WorkflowDefinition $workflowDefinition = null;

	#[ORM\ManyToOne(targetEntity: WorkflowInstance::class)]
	#[ORM\JoinColumn(name: 'active_workflow_instance_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
	private ?WorkflowInstance $activeWorkflowInstance = null;

	#[ORM\Column(name: 'lifecycle_state', type: Types::STRING, length: 64, options: ['default' => 'draft'])]
	private string $lifecycleState = 'draft';

	#[ORM\Column(name: 'is_live', type: Types::BOOLEAN, options: ['default' => false])]
	private bool $isLive = false;

	#[ORM\Column(name: 'review_revision_number', type: Types::INTEGER, nullable: true)]
	private ?int $reviewRevisionNumber = null;

	#[ORM\Column(name: 'scheduled_revision_number', type: Types::INTEGER, nullable: true)]
	private ?int $scheduledRevisionNumber = null;

	#[ORM\Column(name: 'last_published_revision_number', type: Types::INTEGER, nullable: true)]
	private ?int $lastPublishedRevisionNumber = null;

	#[ORM\Column(name: 'publish_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $publishAt = null;

	#[ORM\Column(name: 'unpublish_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $unpublishAt = null;

	#[ORM\Column(name: 'published_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $publishedAt = null;

	#[ORM\Column(name: 'unpublished_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $unpublishedAt = null;

	#[ORM\Column(name: 'archived_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $archivedAt = null;

	#[ORM\Column(name: 'scheduled_by_user_id', type: Types::BIGINT, nullable: true)]
	private int|string|null $scheduledByUserId = null;

	#[ORM\Column(name: 'schedule_last_error', type: Types::TEXT, nullable: true)]
	private ?string $scheduleLastError = null;

	#[ORM\Column(name: 'schedule_attempts', type: Types::INTEGER, options: ['default' => 0])]
	private int $scheduleAttempts = 0;

	#[ORM\Column(name: 'schedule_next_retry_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $scheduleNextRetryAt = null;

	#[ORM\Column(name: 'schedule_claimed_until', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $scheduleClaimedUntil = null;

	#[ORM\Version]
	#[ORM\Column(name: 'lock_version', type: Types::INTEGER, options: ['default' => 1])]
	private int $lockVersion = 1;

	#[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	#[ORM\Column(name: 'updated_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $updatedAt;

	public function __construct(
		int|string $objectId,
		string $objectType,
		int|string $siteId,
		string $lifecycleState = 'draft',
		bool $isLive = false,
	) {
		$this->objectId = $objectId;
		$this->objectType = strtolower(trim($objectType));
		$this->siteId = $siteId;
		$this->lifecycleState = $lifecycleState;
		$this->isLive = $isLive;
		$this->createdAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$this->updatedAt = $this->createdAt;
	}

	public function getObjectId(): int
	{
		return (int) $this->objectId;
	}

	public function getObjectType(): string
	{
		return $this->objectType;
	}

	public function setObjectType(string $objectType): void
	{
		$this->objectType = strtolower(trim($objectType));
		$this->touch();
	}

	public function getSiteId(): int
	{
		return (int) $this->siteId;
	}

	public function setSiteId(int|string $siteId): void
	{
		$this->siteId = $siteId;
		$this->touch();
	}

	public function getWorkflowDefinition(): ?WorkflowDefinition
	{
		return $this->workflowDefinition;
	}

	public function setWorkflowDefinition(?WorkflowDefinition $workflowDefinition): void
	{
		$this->workflowDefinition = $workflowDefinition;
		$this->touch();
	}

	public function getActiveWorkflowInstance(): ?WorkflowInstance
	{
		return $this->activeWorkflowInstance;
	}

	public function setActiveWorkflowInstance(?WorkflowInstance $instance): void
	{
		$this->activeWorkflowInstance = $instance;
		$this->touch();
	}

	public function getLifecycleState(): string
	{
		return $this->lifecycleState;
	}

	public function setLifecycleState(string $lifecycleState): void
	{
		$this->lifecycleState = $lifecycleState;
		$this->touch();
	}

	public function isLive(): bool
	{
		return $this->isLive;
	}

	public function setIsLive(bool $isLive): void
	{
		$this->isLive = $isLive;
		$this->touch();
	}

	public function getReviewRevisionNumber(): ?int
	{
		return $this->reviewRevisionNumber;
	}

	public function setReviewRevisionNumber(?int $number): void
	{
		$this->reviewRevisionNumber = $number;
		$this->touch();
	}

	public function getScheduledRevisionNumber(): ?int
	{
		return $this->scheduledRevisionNumber;
	}

	public function setScheduledRevisionNumber(?int $number): void
	{
		$this->scheduledRevisionNumber = $number;
		$this->touch();
	}

	public function getLastPublishedRevisionNumber(): ?int
	{
		return $this->lastPublishedRevisionNumber;
	}

	public function setLastPublishedRevisionNumber(?int $number): void
	{
		$this->lastPublishedRevisionNumber = $number;
		$this->touch();
	}

	public function getPublishAt(): ?\DateTimeImmutable
	{
		return $this->publishAt;
	}

	public function setPublishAt(?\DateTimeImmutable $publishAt): void
	{
		$this->publishAt = $publishAt;
		$this->touch();
	}

	public function getUnpublishAt(): ?\DateTimeImmutable
	{
		return $this->unpublishAt;
	}

	public function setUnpublishAt(?\DateTimeImmutable $unpublishAt): void
	{
		$this->unpublishAt = $unpublishAt;
		$this->touch();
	}

	public function getPublishedAt(): ?\DateTimeImmutable
	{
		return $this->publishedAt;
	}

	public function setPublishedAt(?\DateTimeImmutable $publishedAt): void
	{
		$this->publishedAt = $publishedAt;
		$this->touch();
	}

	public function getUnpublishedAt(): ?\DateTimeImmutable
	{
		return $this->unpublishedAt;
	}

	public function setUnpublishedAt(?\DateTimeImmutable $unpublishedAt): void
	{
		$this->unpublishedAt = $unpublishedAt;
		$this->touch();
	}

	public function getArchivedAt(): ?\DateTimeImmutable
	{
		return $this->archivedAt;
	}

	public function setArchivedAt(?\DateTimeImmutable $archivedAt): void
	{
		$this->archivedAt = $archivedAt;
		$this->touch();
	}

	public function getScheduledByUserId(): ?int
	{
		return null === $this->scheduledByUserId ? null : (int) $this->scheduledByUserId;
	}

	public function setScheduledByUserId(int|string|null $userId): void
	{
		$this->scheduledByUserId = $userId;
		$this->touch();
	}

	public function getScheduleLastError(): ?string
	{
		return $this->scheduleLastError;
	}

	public function setScheduleLastError(?string $error): void
	{
		$this->scheduleLastError = $error;
		$this->touch();
	}

	public function getScheduleAttempts(): int
	{
		return $this->scheduleAttempts;
	}

	public function recordScheduleFailure(string $error, ?\DateTimeImmutable $nextRetryAt): void
	{
		++$this->scheduleAttempts;
		$this->scheduleLastError = mb_substr($error, 0, 2000);
		$this->scheduleNextRetryAt = $nextRetryAt;
		$this->touch();
	}

	public function clearScheduleErrors(): void
	{
		$this->scheduleAttempts = 0;
		$this->scheduleLastError = null;
		$this->scheduleNextRetryAt = null;
		$this->scheduleClaimedUntil = null;
		$this->touch();
	}

	public function getScheduleNextRetryAt(): ?\DateTimeImmutable
	{
		return $this->scheduleNextRetryAt;
	}

	public function getScheduleClaimedUntil(): ?\DateTimeImmutable
	{
		return $this->scheduleClaimedUntil;
	}

	public function setScheduleClaimedUntil(?\DateTimeImmutable $scheduleClaimedUntil): void
	{
		$this->scheduleClaimedUntil = $scheduleClaimedUntil;
		$this->touch();
	}

	public function getLockVersion(): int
	{
		return $this->lockVersion;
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
		$this->updatedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
	}
}
