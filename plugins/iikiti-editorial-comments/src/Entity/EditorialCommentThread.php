<?php

declare(strict_types=1);

namespace iikiti\Extension\EditorialComments\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\Extension\EditorialComments\Repository\EditorialCommentThreadRepository;

#[ORM\Entity(repositoryClass: EditorialCommentThreadRepository::class)]
#[ORM\Table(name: 'editorial_comment_threads')]
#[ORM\Index(name: 'idx_ect_target_status', columns: ['site_id', 'context_type', 'context_id', 'status'])]
#[ORM\Index(name: 'idx_ect_target_block', columns: ['site_id', 'context_type', 'context_id', 'block_id'])]
#[ORM\Index(name: 'idx_ect_workflow', columns: ['workflow_instance_id', 'status'])]
class EditorialCommentThread
{
	public const string STATUS_OPEN = 'open';
	public const string STATUS_RESOLVED = 'resolved';

	#[ORM\Id]
	#[ORM\GeneratedValue(strategy: 'IDENTITY')]
	#[ORM\Column(type: Types::BIGINT)]
	private int|string|null $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'context_type', type: Types::STRING, length: 32)]
	private string $contextType;

	#[ORM\Column(name: 'context_id', type: Types::BIGINT)]
	private int $contextId;

	#[ORM\Column(name: 'content_locale', type: Types::STRING, length: 35, nullable: true)]
	private ?string $contentLocale;

	#[ORM\Column(name: 'block_id', type: Types::STRING, length: 128, nullable: true)]
	private ?string $blockId;

	#[ORM\Column(name: 'block_label_snapshot', type: Types::STRING, length: 160, nullable: true)]
	private ?string $blockLabelSnapshot;

	#[ORM\Column(name: 'status', type: Types::STRING, length: 16, options: ['default' => self::STATUS_OPEN])]
	private string $status = self::STATUS_OPEN;

	#[ORM\Column(name: 'workflow_instance_id', type: Types::BIGINT, nullable: true)]
	private ?int $workflowInstanceId = null;

	#[ORM\Column(name: 'created_by_user_id', type: Types::BIGINT, nullable: true)]
	private ?int $createdByUserId;

	#[ORM\Column(name: 'resolved_by_user_id', type: Types::BIGINT, nullable: true)]
	private ?int $resolvedByUserId = null;

	#[ORM\Column(name: 'resolved_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $resolvedAt = null;

	#[ORM\Column(name: 'reply_count', type: Types::INTEGER, options: ['default' => 0])]
	private int $replyCount = 0;

	#[ORM\Column(name: 'last_activity_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $lastActivityAt;

	#[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	#[ORM\Column(name: 'updated_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $updatedAt;

	public function __construct(
		int $siteId,
		string $contextType,
		int $contextId,
		?int $createdByUserId,
		?string $blockId = null,
		?string $blockLabelSnapshot = null,
		?string $contentLocale = null,
		?int $workflowInstanceId = null,
	) {
		$this->siteId = $siteId;
		$this->contextType = $contextType;
		$this->contextId = $contextId;
		$this->createdByUserId = $createdByUserId;
		$this->blockId = null !== $blockId && '' !== trim($blockId) ? mb_substr(trim($blockId), 0, 128) : null;
		$this->blockLabelSnapshot = null !== $blockLabelSnapshot && '' !== trim($blockLabelSnapshot) ? mb_substr(trim($blockLabelSnapshot), 0, 160) : null;
		$this->contentLocale = null !== $contentLocale && '' !== trim($contentLocale) ? mb_substr(trim($contentLocale), 0, 35) : null;
		$this->workflowInstanceId = $workflowInstanceId;
		$now = new \DateTimeImmutable();
		$this->createdAt = $now;
		$this->updatedAt = $now;
		$this->lastActivityAt = $now;
	}

	public function getId(): ?int
	{
		return null !== $this->id ? (int) $this->id : null;
	}

	public function getSiteId(): int
	{
		return $this->siteId;
	}

	public function getContextType(): string
	{
		return $this->contextType;
	}

	public function getContextId(): int
	{
		return $this->contextId;
	}

	public function getContentLocale(): ?string
	{
		return $this->contentLocale;
	}

	public function getBlockId(): ?string
	{
		return $this->blockId;
	}

	public function getBlockLabelSnapshot(): ?string
	{
		return $this->blockLabelSnapshot;
	}

	public function getStatus(): string
	{
		return $this->status;
	}

	public function isOpen(): bool
	{
		return self::STATUS_OPEN === $this->status;
	}

	public function getWorkflowInstanceId(): ?int
	{
		return $this->workflowInstanceId;
	}

	public function setWorkflowInstanceId(?int $workflowInstanceId): void
	{
		$this->workflowInstanceId = $workflowInstanceId;
		$this->updatedAt = new \DateTimeImmutable();
	}

	public function getCreatedByUserId(): ?int
	{
		return $this->createdByUserId;
	}

	public function getResolvedByUserId(): ?int
	{
		return $this->resolvedByUserId;
	}

	public function getResolvedAt(): ?\DateTimeImmutable
	{
		return $this->resolvedAt;
	}

	public function getReplyCount(): int
	{
		return $this->replyCount;
	}

	public function incrementReplyCount(): void
	{
		++$this->replyCount;
		$now = new \DateTimeImmutable();
		$this->lastActivityAt = $now;
		$this->updatedAt = $now;
	}

	public function decrementReplyCount(): void
	{
		$this->replyCount = max(0, $this->replyCount - 1);
		$now = new \DateTimeImmutable();
		$this->lastActivityAt = $now;
		$this->updatedAt = $now;
	}

	public function touchActivity(): void
	{
		$now = new \DateTimeImmutable();
		$this->lastActivityAt = $now;
		$this->updatedAt = $now;
	}

	public function resolve(?int $userId): void
	{
		$now = new \DateTimeImmutable();
		$this->status = self::STATUS_RESOLVED;
		$this->resolvedByUserId = $userId;
		$this->resolvedAt = $now;
		$this->lastActivityAt = $now;
		$this->updatedAt = $now;
	}

	public function reopen(): void
	{
		$now = new \DateTimeImmutable();
		$this->status = self::STATUS_OPEN;
		$this->resolvedByUserId = null;
		$this->resolvedAt = null;
		$this->lastActivityAt = $now;
		$this->updatedAt = $now;
	}

	public function getLastActivityAt(): \DateTimeImmutable
	{
		return $this->lastActivityAt;
	}

	public function getCreatedAt(): \DateTimeImmutable
	{
		return $this->createdAt;
	}

	public function getUpdatedAt(): \DateTimeImmutable
	{
		return $this->updatedAt;
	}
}
