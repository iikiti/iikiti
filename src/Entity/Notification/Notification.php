<?php

declare(strict_types=1);

namespace iikiti\CMS\Entity\Notification;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\CMS\Notification\NotificationSeverity;
use iikiti\CMS\Repository\Notification\NotificationRepository;

/**
 * Standalone per-user in-app notification record.
 *
 * Justified standalone entity (see `docs/database-objects.md`): high-volume
 * operational rows requiring partial unread indexes, partial unique dedupe
 * constraints, retention pruning, and `TableExportPolicy::EXCLUDED` isolation.
 */
#[ORM\Entity(repositoryClass: NotificationRepository::class)]
#[ORM\Table(name: 'notifications')]
#[ORM\Index(name: 'idx_notifications_recipient_site_created', columns: ['recipient_user_id', 'site_id', 'created_at'])]
#[ORM\Index(name: 'idx_notifications_created_at', columns: ['created_at'])]
class Notification
{
	#[ORM\Id]
	#[ORM\GeneratedValue(strategy: 'IDENTITY')]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'recipient_user_id', type: Types::BIGINT)]
	private int $recipientUserId;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT, options: ['default' => 0])]
	private int $siteId;

	#[ORM\Column(type: Types::STRING, length: 64)]
	private string $category;

	#[ORM\Column(type: Types::STRING, length: 16, options: ['default' => 'info'])]
	private string $severity;

	#[ORM\Column(type: Types::STRING, length: 255)]
	private string $title;

	#[ORM\Column(type: Types::TEXT)]
	private string $body;

	#[ORM\Column(name: 'action_url', type: Types::STRING, length: 512, nullable: true)]
	private ?string $actionUrl;

	#[ORM\Column(name: 'entity_type', type: Types::STRING, length: 64, nullable: true)]
	private ?string $entityType;

	#[ORM\Column(name: 'entity_id', type: Types::BIGINT, nullable: true)]
	private ?int $entityId;

	#[ORM\Column(name: 'actor_user_id', type: Types::BIGINT, nullable: true)]
	private ?int $actorUserId;

	/** @var array<string, mixed> */
	#[ORM\Column(type: Types::JSON, options: ['jsonb' => true, 'default' => '{}'])]
	private array $payload;

	#[ORM\Column(name: 'dedupe_key', type: Types::STRING, length: 191, nullable: true)]
	private ?string $dedupeKey;

	#[ORM\Column(name: 'in_app_visible', type: Types::BOOLEAN, options: ['default' => true])]
	private bool $inAppVisible = true;

	#[ORM\Column(name: 'read_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $readAt = null;

	#[ORM\Column(name: 'archived_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $archivedAt = null;

	#[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	/**
	 * @param array<string, mixed> $payload
	 */
	public function __construct(
		int $recipientUserId,
		string $category,
		string $title,
		string $body,
		int $siteId = 0,
		NotificationSeverity|string $severity = NotificationSeverity::Info,
		?string $actionUrl = null,
		?string $entityType = null,
		?int $entityId = null,
		?int $actorUserId = null,
		array $payload = [],
		?string $dedupeKey = null,
		?\DateTimeImmutable $createdAt = null,
		bool $inAppVisible = true,
	) {
		$this->recipientUserId = $recipientUserId;
		$this->siteId = $siteId;
		$this->category = $category;
		$this->severity = $severity instanceof NotificationSeverity ? $severity->value : $severity;
		$this->title = mb_substr($title, 0, 255);
		$this->body = $body;
		$this->actionUrl = $actionUrl;
		$this->entityType = $entityType;
		$this->entityId = $entityId;
		$this->actorUserId = $actorUserId;
		$this->payload = $payload;
		$this->dedupeKey = $dedupeKey;
		$this->createdAt = $createdAt ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$this->inAppVisible = $inAppVisible;
	}

	public function isInAppVisible(): bool
	{
		return $this->inAppVisible;
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getRecipientUserId(): int
	{
		return $this->recipientUserId;
	}

	public function getSiteId(): int
	{
		return $this->siteId;
	}

	public function getCategory(): string
	{
		return $this->category;
	}

	public function getSeverity(): string
	{
		return $this->severity;
	}

	public function getTitle(): string
	{
		return $this->title;
	}

	public function getBody(): string
	{
		return $this->body;
	}

	public function getActionUrl(): ?string
	{
		return $this->actionUrl;
	}

	public function getEntityType(): ?string
	{
		return $this->entityType;
	}

	public function getEntityId(): ?int
	{
		return $this->entityId;
	}

	public function getActorUserId(): ?int
	{
		return $this->actorUserId;
	}

	/** @return array<string, mixed> */
	public function getPayload(): array
	{
		return $this->payload;
	}

	public function getDedupeKey(): ?string
	{
		return $this->dedupeKey;
	}

	public function getReadAt(): ?\DateTimeImmutable
	{
		return $this->readAt;
	}

	public function isRead(): bool
	{
		return null !== $this->readAt;
	}

	public function markRead(?\DateTimeImmutable $at = null): void
	{
		$this->readAt = $at ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
	}

	public function markUnread(): void
	{
		$this->readAt = null;
	}

	public function getArchivedAt(): ?\DateTimeImmutable
	{
		return $this->archivedAt;
	}

	public function isArchived(): bool
	{
		return null !== $this->archivedAt;
	}

	public function archive(?\DateTimeImmutable $at = null): void
	{
		$this->archivedAt = $at ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
	}

	public function getCreatedAt(): \DateTimeImmutable
	{
		return $this->createdAt;
	}

	/** @return array<string, mixed> */
	public function toArray(): array
	{
		return [
			'id' => $this->id,
			'recipientUserId' => $this->recipientUserId,
			'siteId' => $this->siteId,
			'category' => $this->category,
			'severity' => $this->severity,
			'title' => $this->title,
			'body' => $this->body,
			'actionUrl' => $this->actionUrl,
			'entityType' => $this->entityType,
			'entityId' => $this->entityId,
			'actorUserId' => $this->actorUserId,
			'read' => $this->isRead(),
			'readAt' => $this->readAt?->format(\DateTimeInterface::ATOM),
			'archived' => $this->isArchived(),
			'archivedAt' => $this->archivedAt?->format(\DateTimeInterface::ATOM),
			'createdAt' => $this->createdAt->format(\DateTimeInterface::ATOM),
		];
	}
}
