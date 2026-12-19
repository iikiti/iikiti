<?php

declare(strict_types=1);

namespace iikiti\Extension\Events\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'events_tickets')]
#[ORM\UniqueConstraint(name: 'uniq_evt_ticket_site_code', columns: ['site_id', 'ticket_code'])]
#[ORM\UniqueConstraint(name: 'uniq_evt_ticket_site_token_hash', columns: ['site_id', 'checkin_token_hash'])]
#[ORM\Index(name: 'idx_evt_ticket_site_occ', columns: ['site_id', 'occurrence_id'])]
#[ORM\Index(name: 'idx_evt_ticket_booking', columns: ['booking_id'])]
class EventTicket
{
	public const string STATUS_ISSUED = 'issued';
	public const string STATUS_CHECKED_IN = 'checked_in';
	public const string STATUS_CANCELLED = 'cancelled';
	public const string STATUS_REFUNDED = 'refunded';

	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'booking_id', type: Types::BIGINT)]
	private int $bookingId;

	#[ORM\Column(name: 'event_id', type: Types::BIGINT)]
	private int $eventId;

	#[ORM\Column(name: 'occurrence_id', type: Types::BIGINT)]
	private int $occurrenceId;

	#[ORM\Column(name: 'tier_id', type: Types::BIGINT)]
	private int $tierId;

	#[ORM\Column(name: 'ticket_code', type: Types::STRING, length: 32)]
	private string $ticketCode;

	#[ORM\Column(name: 'holder_name', type: Types::STRING, length: 191)]
	private string $holderName;

	#[ORM\Column(name: 'holder_email', type: Types::STRING, length: 191)]
	private string $holderEmail;

	#[ORM\Column(name: 'checkin_token_hash', type: Types::STRING, length: 64)]
	private string $checkinTokenHash;

	#[ORM\Column(name: 'status', type: Types::STRING, length: 24)]
	private string $status = self::STATUS_ISSUED;

	#[ORM\Column(name: 'checked_in_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $checkedInAt = null;

	#[ORM\Column(name: 'checked_in_by_user_id', type: Types::BIGINT, nullable: true)]
	private ?int $checkedInByUserId = null;

	#[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	public function __construct(
		int $siteId,
		int $bookingId,
		int $eventId,
		int $occurrenceId,
		int $tierId,
		string $ticketCode,
		string $holderName,
		string $holderEmail,
		string $checkinTokenHash,
	) {
		$this->siteId = $siteId;
		$this->bookingId = $bookingId;
		$this->eventId = $eventId;
		$this->occurrenceId = $occurrenceId;
		$this->tierId = $tierId;
		$this->ticketCode = strtoupper(trim($ticketCode));
		$this->holderName = trim($holderName);
		$this->holderEmail = strtolower(trim($holderEmail));
		$this->checkinTokenHash = $checkinTokenHash;
		$this->createdAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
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

	public function getEventId(): int
	{
		return $this->eventId;
	}

	public function getOccurrenceId(): int
	{
		return $this->occurrenceId;
	}

	public function getTierId(): int
	{
		return $this->tierId;
	}

	public function getTicketCode(): string
	{
		return $this->ticketCode;
	}

	public function getHolderName(): string
	{
		return $this->holderName;
	}

	public function setHolderName(string $name): self
	{
		$this->holderName = trim($name);

		return $this;
	}

	public function getHolderEmail(): string
	{
		return $this->holderEmail;
	}

	public function setHolderEmail(string $email): self
	{
		$this->holderEmail = strtolower(trim($email));

		return $this;
	}

	public function getCheckinTokenHash(): string
	{
		return $this->checkinTokenHash;
	}

	public function setCheckinTokenHash(string $hash): self
	{
		$this->checkinTokenHash = $hash;

		return $this;
	}

	public function getStatus(): string
	{
		return $this->status;
	}

	public function setStatus(string $status): self
	{
		$this->status = $status;

		return $this;
	}

	public function getCheckedInAt(): ?\DateTimeImmutable
	{
		return $this->checkedInAt;
	}

	public function getCheckedInByUserId(): ?int
	{
		return $this->checkedInByUserId;
	}

	public function markCheckedIn(?int $userId): self
	{
		$this->status = self::STATUS_CHECKED_IN;
		$this->checkedInAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$this->checkedInByUserId = $userId;

		return $this;
	}

	public function getCreatedAt(): \DateTimeImmutable
	{
		return $this->createdAt;
	}
}
