<?php

declare(strict_types=1);

namespace iikiti\Extension\Events\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'events_reminders')]
#[ORM\UniqueConstraint(name: 'uniq_evt_reminder_booking_type', columns: ['booking_id', 'reminder_type'])]
class EventReminderLog
{
	public const string TYPE_24H = '24h';
	public const string TYPE_2H = '2h';
	public const string TYPE_CUSTOM = 'custom';

	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'booking_id', type: Types::BIGINT)]
	private int $bookingId;

	#[ORM\Column(name: 'reminder_type', type: Types::STRING, length: 32)]
	private string $reminderType;

	#[ORM\Column(name: 'sent_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $sentAt;

	public function __construct(int $siteId, int $bookingId, string $reminderType)
	{
		$this->siteId = $siteId;
		$this->bookingId = $bookingId;
		$this->reminderType = substr(trim($reminderType), 0, 32);
		$this->sentAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getSiteId(): int
	{
		return $this->siteId;
	}

	public function getBookingId(): int
	{
		return $this->bookingId;
	}

	public function getReminderType(): string
	{
		return $this->reminderType;
	}

	public function getSentAt(): \DateTimeImmutable
	{
		return $this->sentAt;
	}
}
