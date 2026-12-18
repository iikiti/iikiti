<?php

declare(strict_types=1);

namespace iikiti\Extension\EditorialComments\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\Extension\EditorialComments\Repository\EditorialCommentRepository;

#[ORM\Entity(repositoryClass: EditorialCommentRepository::class)]
#[ORM\Table(name: 'editorial_comments')]
#[ORM\Index(name: 'idx_ec_thread_created', columns: ['thread_id', 'created_at'])]
#[ORM\Index(name: 'idx_ec_site_author', columns: ['site_id', 'author_user_id'])]
class EditorialComment
{
	#[ORM\Id]
	#[ORM\GeneratedValue(strategy: 'IDENTITY')]
	#[ORM\Column(type: Types::BIGINT)]
	private int|string|null $id = null;

	#[ORM\ManyToOne(targetEntity: EditorialCommentThread::class)]
	#[ORM\JoinColumn(name: 'thread_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
	private EditorialCommentThread $thread;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'author_user_id', type: Types::BIGINT, nullable: true)]
	private ?int $authorUserId;

	#[ORM\Column(name: 'author_display_name', type: Types::STRING, length: 160)]
	private string $authorDisplayName;

	#[ORM\Column(name: 'body', type: Types::TEXT)]
	private string $body;

	/** @var list<int> */
	#[ORM\Column(name: 'mentioned_user_ids', type: Types::JSON, options: ['jsonb' => true, 'default' => '[]'])]
	private array $mentionedUserIds = [];

	#[ORM\Column(name: 'edited_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $editedAt = null;

	#[ORM\Column(name: 'deleted_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $deletedAt = null;

	#[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	/**
	 * @param list<int> $mentionedUserIds
	 */
	public function __construct(
		EditorialCommentThread $thread,
		int $siteId,
		?int $authorUserId,
		string $authorDisplayName,
		string $body,
		array $mentionedUserIds = [],
	) {
		$this->thread = $thread;
		$this->siteId = $siteId;
		$this->authorUserId = $authorUserId;
		$trimmedName = trim($authorDisplayName);
		$this->authorDisplayName = mb_substr('' !== $trimmedName ? $trimmedName : 'Editor', 0, 160);
		$this->body = $body;
		$this->mentionedUserIds = array_values(array_unique(array_map(static fn (int $id): int => $id, $mentionedUserIds)));
		$this->createdAt = new \DateTimeImmutable();
	}

	public function getId(): ?int
	{
		return null !== $this->id ? (int) $this->id : null;
	}

	public function getThread(): EditorialCommentThread
	{
		return $this->thread;
	}

	public function getSiteId(): int
	{
		return $this->siteId;
	}

	public function getAuthorUserId(): ?int
	{
		return $this->authorUserId;
	}

	public function getAuthorDisplayName(): string
	{
		return $this->authorDisplayName;
	}

	public function getBody(): string
	{
		return $this->body;
	}

	/** @return list<int> */
	public function getMentionedUserIds(): array
	{
		return $this->mentionedUserIds;
	}

	/**
	 * @param list<int> $mentionedUserIds
	 */
	public function edit(string $body, array $mentionedUserIds): void
	{
		$this->body = $body;
		$this->mentionedUserIds = array_values(array_unique(array_map(static fn (int $id): int => $id, $mentionedUserIds)));
		$this->editedAt = new \DateTimeImmutable();
	}

	public function softDelete(): void
	{
		$this->body = '';
		$this->mentionedUserIds = [];
		$this->deletedAt = new \DateTimeImmutable();
	}

	public function redactAuthor(): void
	{
		$this->authorUserId = null;
		$this->authorDisplayName = 'Deleted user';
	}

	public function isDeleted(): bool
	{
		return null !== $this->deletedAt;
	}

	public function getEditedAt(): ?\DateTimeImmutable
	{
		return $this->editedAt;
	}

	public function getDeletedAt(): ?\DateTimeImmutable
	{
		return $this->deletedAt;
	}

	public function getCreatedAt(): \DateTimeImmutable
	{
		return $this->createdAt;
	}
}
