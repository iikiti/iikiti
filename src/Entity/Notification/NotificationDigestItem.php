<?php

declare(strict_types=1);

namespace iikiti\CMS\Entity\Notification;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\CMS\Repository\Notification\NotificationDigestItemRepository;

/**
 * Queued notification item waiting to be sent in a daily or weekly digest email.
 */
#[ORM\Entity(repositoryClass: NotificationDigestItemRepository::class)]
#[ORM\Table(name: 'notification_digest_items')]
#[ORM\UniqueConstraint(name: 'uniq_notif_digest_item', columns: ['notification_id', 'channel'])]
class NotificationDigestItem
{
	#[ORM\Id]
	#[ORM\GeneratedValue(strategy: 'IDENTITY')]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'notification_id', type: Types::BIGINT)]
	private int $notificationId;

	#[ORM\Column(name: 'recipient_user_id', type: Types::BIGINT)]
	private int $recipientUserId;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT, options: ['default' => 0])]
	private int $siteId;

	#[ORM\Column(type: Types::STRING, length: 32, options: ['default' => 'email'])]
	private string $channel;

	#[ORM\Column(type: Types::STRING, length: 16)]
	private string $cadence;

	#[ORM\Column(name: 'scheduled_for', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $scheduledFor;

	#[ORM\Column(name: 'claimed_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $claimedAt = null;

	#[ORM\Column(name: 'sent_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $sentAt = null;

	#[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	public function __construct(
		int $notificationId,
		int $recipientUserId,
		int $siteId,
		string $channel,
		string $cadence,
		\DateTimeImmutable $scheduledFor,
		?\DateTimeImmutable $createdAt = null,
	) {
		$this->notificationId = $notificationId;
		$this->recipientUserId = $recipientUserId;
		$this->siteId = $siteId;
		$this->channel = $channel;
		$this->cadence = $cadence;
		$this->scheduledFor = $scheduledFor;
		$this->createdAt = $createdAt ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getNotificationId(): int
	{
		return $this->notificationId;
	}

	public function getRecipientUserId(): int
	{
		return $this->recipientUserId;
	}

	public function getSiteId(): int
	{
		return $this->siteId;
	}

	public function getChannel(): string
	{
		return $this->channel;
	}

	public function getCadence(): string
	{
		return $this->cadence;
	}

	public function getScheduledFor(): \DateTimeImmutable
	{
		return $this->scheduledFor;
	}

	public function getClaimedAt(): ?\DateTimeImmutable
	{
		return $this->claimedAt;
	}

	public function getSentAt(): ?\DateTimeImmutable
	{
		return $this->sentAt;
	}

	public function getCreatedAt(): \DateTimeImmutable
	{
		return $this->createdAt;
	}
}
