<?php

declare(strict_types=1);

namespace iikiti\Extension\Comments\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\CMS\Entity\Attribute\DbObjectDiscriminator;
use iikiti\CMS\Entity\DbObject;
use iikiti\Extension\Comments\Repository\CommentRepository;

#[ORM\Entity(repositoryClass: CommentRepository::class)]
#[DbObjectDiscriminator('comment')]
class Comment extends DbObject
{
	public const SITE_SPECIFIC = true;

	public const STATUS_PENDING = 'pending';
	public const STATUS_APPROVED = 'approved';
	public const STATUS_REJECTED = 'rejected';
	public const STATUS_SPAM = 'spam';
	public const STATUS_DELETED = 'deleted';

	/** @var list<string> */
	public const STATUSES = [
		self::STATUS_PENDING,
		self::STATUS_APPROVED,
		self::STATUS_REJECTED,
		self::STATUS_SPAM,
		self::STATUS_DELETED,
	];

	#[ORM\Column(name: 'comment_target_id', type: Types::BIGINT, nullable: true)]
	private ?string $targetId = null;

	#[ORM\Column(name: 'comment_target_type', type: Types::STRING, length: 128, nullable: true)]
	private ?string $targetType = null;

	#[ORM\Column(name: 'comment_parent_id', type: Types::BIGINT, nullable: true)]
	private ?string $parentId = null;

	#[ORM\Column(name: 'comment_root_id', type: Types::BIGINT, nullable: true)]
	private ?string $rootId = null;

	#[ORM\Column(name: 'comment_depth', type: Types::SMALLINT, nullable: true)]
	private ?int $depth = 0;

	#[ORM\Column(name: 'comment_author_name', type: Types::STRING, length: 160, nullable: true)]
	private ?string $authorName = null;

	#[ORM\Column(name: 'comment_author_email', type: Types::STRING, length: 254, nullable: true)]
	private ?string $authorEmail = null;

	#[ORM\Column(name: 'comment_author_url', type: Types::STRING, length: 512, nullable: true)]
	private ?string $authorUrl = null;

	#[ORM\Column(name: 'comment_body_html', type: Types::TEXT, nullable: true)]
	private ?string $bodyHtml = null;

	#[ORM\Column(name: 'comment_body_text', type: Types::TEXT, nullable: true)]
	private ?string $bodyText = null;

	#[ORM\Column(name: 'comment_ip_hash', type: Types::STRING, length: 64, nullable: true)]
	private ?string $ipHash = null;

	#[ORM\Column(name: 'comment_spam_score', type: Types::SMALLINT, nullable: true)]
	private ?int $spamScore = 0;

	/** @var list<array<string, mixed>>|null */
	#[ORM\Column(name: 'comment_spam_signals', type: Types::JSON, nullable: true)]
	private ?array $spamSignals = null;

	#[ORM\Column(name: 'comment_edited_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $editedAt = null;

	#[ORM\Column(name: 'comment_deleted_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $deletedAt = null;

	public function getTargetId(): ?int
	{
		return null !== $this->targetId ? (int) $this->targetId : null;
	}

	public function setTargetId(int|string $targetId): static
	{
		$this->targetId = (string) $targetId;

		return $this;
	}

	public function getTargetType(): ?string
	{
		return $this->targetType;
	}

	public function setTargetType(string $targetType): static
	{
		$this->targetType = $targetType;

		return $this;
	}

	public function getParentId(): ?int
	{
		return null !== $this->parentId ? (int) $this->parentId : null;
	}

	public function setParentId(int|string|null $parentId): static
	{
		$this->parentId = null !== $parentId ? (string) $parentId : null;

		return $this;
	}

	public function getRootId(): ?int
	{
		return null !== $this->rootId ? (int) $this->rootId : null;
	}

	public function setRootId(int|string|null $rootId): static
	{
		$this->rootId = null !== $rootId ? (string) $rootId : null;

		return $this;
	}

	public function getDepth(): int
	{
		return $this->depth ?? 0;
	}

	public function setDepth(int $depth): static
	{
		$this->depth = max(0, $depth);

		return $this;
	}

	public function getAuthorName(): ?string
	{
		return $this->authorName;
	}

	public function setAuthorName(?string $authorName): static
	{
		$this->authorName = $authorName;

		return $this;
	}

	public function getAuthorEmail(): ?string
	{
		return $this->authorEmail;
	}

	public function setAuthorEmail(?string $authorEmail): static
	{
		$this->authorEmail = null !== $authorEmail ? mb_strtolower(trim($authorEmail)) : null;

		return $this;
	}

	public function getAuthorUrl(): ?string
	{
		return $this->authorUrl;
	}

	public function setAuthorUrl(?string $authorUrl): static
	{
		$this->authorUrl = $authorUrl;

		return $this;
	}

	public function getBodyHtml(): ?string
	{
		return $this->bodyHtml;
	}

	public function setBodyHtml(?string $bodyHtml): static
	{
		$this->bodyHtml = $bodyHtml;

		return $this;
	}

	public function getBodyText(): ?string
	{
		return $this->bodyText;
	}

	public function setBodyText(?string $bodyText): static
	{
		$this->bodyText = $bodyText;

		return $this;
	}

	public function getIpHash(): ?string
	{
		return $this->ipHash;
	}

	public function setIpHash(?string $ipHash): static
	{
		$this->ipHash = $ipHash;

		return $this;
	}

	public function getSpamScore(): int
	{
		return $this->spamScore ?? 0;
	}

	public function setSpamScore(int $spamScore): static
	{
		$this->spamScore = $spamScore;

		return $this;
	}

	/** @return list<array<string, mixed>> */
	public function getSpamSignals(): array
	{
		return $this->spamSignals ?? [];
	}

	/** @param list<array<string, mixed>>|null $spamSignals */
	public function setSpamSignals(?array $spamSignals): static
	{
		$this->spamSignals = $spamSignals;

		return $this;
	}

	public function getEditedAt(): ?\DateTimeImmutable
	{
		return $this->editedAt;
	}

	public function setEditedAt(?\DateTimeImmutable $editedAt): static
	{
		$this->editedAt = $editedAt;

		return $this;
	}

	public function getDeletedAt(): ?\DateTimeImmutable
	{
		return $this->deletedAt;
	}

	public function setDeletedAt(?\DateTimeImmutable $deletedAt): static
	{
		$this->deletedAt = $deletedAt;

		return $this;
	}

	public function isDeleted(): bool
	{
		return null !== $this->deletedAt || self::STATUS_DELETED === $this->getPublishState();
	}

	public function getStatus(): string
	{
		return $this->getPublishState() ?? self::STATUS_PENDING;
	}

	/**
	 * Synchronizes moderation status and DbObject::is_published in lockstep.
	 * Explicitly sets is_published = false (never null) for non-approved/deleted rows.
	 */
	public function setStatus(string $status): static
	{
		if (!in_array($status, self::STATUSES, true)) {
			throw new \InvalidArgumentException(sprintf('Invalid comment status "%s".', $status));
		}

		$this->setPublishState($status);
		$this->setIsPublished(self::STATUS_APPROVED === $status && null === $this->deletedAt);

		return $this;
	}

	public function markDeleted(?\DateTimeImmutable $deletedAt = null): static
	{
		$this->deletedAt = $deletedAt ?? new \DateTimeImmutable();
		$this->setPublishState(self::STATUS_DELETED);
		$this->setIsPublished(false);
		$this->authorName = null;
		$this->authorEmail = null;
		$this->authorUrl = null;
		$this->bodyHtml = null;
		$this->bodyText = null;

		return $this;
	}
}
