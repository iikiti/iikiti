<?php

declare(strict_types=1);

namespace iikiti\Extension\EditorialComments\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\Extension\EditorialComments\Repository\EditorialCommentMentionRepository;

#[ORM\Entity(repositoryClass: EditorialCommentMentionRepository::class)]
#[ORM\Table(name: 'editorial_comment_mentions')]
#[ORM\UniqueConstraint(name: 'uq_ecm_comment_user', columns: ['comment_id', 'mentioned_user_id'])]
#[ORM\Index(name: 'idx_ecm_site_user_thread', columns: ['site_id', 'mentioned_user_id', 'thread_id'])]
class EditorialCommentMention
{
	#[ORM\Id]
	#[ORM\GeneratedValue(strategy: 'IDENTITY')]
	#[ORM\Column(type: Types::BIGINT)]
	private int|string|null $id = null;

	#[ORM\ManyToOne(targetEntity: EditorialComment::class)]
	#[ORM\JoinColumn(name: 'comment_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
	private EditorialComment $comment;

	#[ORM\ManyToOne(targetEntity: EditorialCommentThread::class)]
	#[ORM\JoinColumn(name: 'thread_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
	private EditorialCommentThread $thread;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'mentioned_user_id', type: Types::BIGINT)]
	private int $mentionedUserId;

	#[ORM\Column(name: 'workflow_task_id', type: Types::BIGINT, nullable: true)]
	private ?int $workflowTaskId = null;

	#[ORM\Column(name: 'notified_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $notifiedAt = null;

	#[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	public function __construct(
		EditorialComment $comment,
		EditorialCommentThread $thread,
		int $siteId,
		int $mentionedUserId,
	) {
		$this->comment = $comment;
		$this->thread = $thread;
		$this->siteId = $siteId;
		$this->mentionedUserId = $mentionedUserId;
		$this->createdAt = new \DateTimeImmutable();
	}

	public function getId(): ?int
	{
		return null !== $this->id ? (int) $this->id : null;
	}

	public function getComment(): EditorialComment
	{
		return $this->comment;
	}

	public function getThread(): EditorialCommentThread
	{
		return $this->thread;
	}

	public function getSiteId(): int
	{
		return $this->siteId;
	}

	public function getMentionedUserId(): int
	{
		return $this->mentionedUserId;
	}

	public function getWorkflowTaskId(): ?int
	{
		return $this->workflowTaskId;
	}

	public function setWorkflowTaskId(?int $workflowTaskId): void
	{
		$this->workflowTaskId = $workflowTaskId;
	}

	public function getNotifiedAt(): ?\DateTimeImmutable
	{
		return $this->notifiedAt;
	}

	public function markNotified(): void
	{
		$this->notifiedAt = new \DateTimeImmutable();
	}

	public function getCreatedAt(): \DateTimeImmutable
	{
		return $this->createdAt;
	}
}
