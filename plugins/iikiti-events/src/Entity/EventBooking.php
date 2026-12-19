<?php

declare(strict_types=1);

namespace iikiti\Extension\Events\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'events_bookings')]
#[ORM\UniqueConstraint(name: 'uniq_evt_booking_site_number', columns: ['site_id', 'booking_number'])]
#[ORM\Index(name: 'idx_evt_booking_site_state', columns: ['site_id', 'state', 'created_at'])]
#[ORM\Index(name: 'idx_evt_booking_site_email', columns: ['site_id', 'attendee_email'])]
#[ORM\Index(name: 'idx_evt_booking_occ', columns: ['site_id', 'occurrence_id'])]
class EventBooking
{
	public const string KIND_EVENT_REGISTRATION = 'event_registration';
	public const string KIND_RESOURCE_BOOKING = 'resource_booking';

	public const string STATE_DRAFT = 'draft';
	public const string STATE_HELD = 'held';
	public const string STATE_AWAITING_PAYMENT = 'awaiting_payment';
	public const string STATE_DEPOSIT_PAID = 'deposit_paid';
	public const string STATE_CONFIRMED = 'confirmed';
	public const string STATE_CANCELLED = 'cancelled';
	public const string STATE_REFUNDED = 'refunded';
	public const string STATE_EXPIRED = 'expired';
	public const string STATE_NO_SHOW = 'no_show';

	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'booking_number', type: Types::STRING, length: 64)]
	private string $bookingNumber;

	#[ORM\Column(name: 'booking_kind', type: Types::STRING, length: 32)]
	private string $bookingKind;

	#[ORM\Column(name: 'event_id', type: Types::BIGINT, nullable: true)]
	private ?int $eventId = null;

	#[ORM\Column(name: 'occurrence_id', type: Types::BIGINT, nullable: true)]
	private ?int $occurrenceId = null;

	#[ORM\Column(name: 'resource_id', type: Types::BIGINT, nullable: true)]
	private ?int $resourceId = null;

	#[ORM\Column(name: 'slot_start_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $slotStartAt = null;

	#[ORM\Column(name: 'slot_end_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $slotEndAt = null;

	#[ORM\Column(name: 'user_id', type: Types::BIGINT, nullable: true)]
	private ?int $userId = null;

	#[ORM\Column(name: 'attendee_name', type: Types::STRING, length: 191)]
	private string $attendeeName;

	#[ORM\Column(name: 'attendee_email', type: Types::STRING, length: 191)]
	private string $attendeeEmail;

	#[ORM\Column(name: 'attendee_phone', type: Types::STRING, length: 64, nullable: true)]
	private ?string $attendeePhone = null;

	#[ORM\Column(name: 'state', type: Types::STRING, length: 32)]
	private string $state = self::STATE_DRAFT;

	#[ORM\Column(name: 'total_minor', type: Types::BIGINT)]
	private int $totalMinor = 0;

	#[ORM\Column(name: 'deposit_due_minor', type: Types::BIGINT)]
	private int $depositDueMinor = 0;

	#[ORM\Column(name: 'amount_paid_minor', type: Types::BIGINT)]
	private int $amountPaidMinor = 0;

	#[ORM\Column(name: 'currency_code', type: Types::STRING, length: 3)]
	private string $currencyCode = 'USD';

	#[ORM\Column(name: 'ecommerce_order_id', type: Types::BIGINT, nullable: true)]
	private ?int $ecommerceOrderId = null;

	#[ORM\Column(name: 'balance_order_id', type: Types::BIGINT, nullable: true)]
	private ?int $balanceOrderId = null;

	#[ORM\Column(name: 'guest_access_token_hash', type: Types::STRING, length: 64, nullable: true)]
	private ?string $guestAccessTokenHash = null;

	#[ORM\Column(name: 'guest_access_token_expires_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $guestAccessTokenExpiresAt = null;

	/** @var array<string, mixed>|null */
	#[ORM\Column(name: 'custom_answers_json', type: Types::JSON, nullable: true)]
	private ?array $customAnswersJson = null;

	#[ORM\Column(name: 'notes', type: Types::TEXT, nullable: true)]
	private ?string $notes = null;

	#[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	#[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $updatedAt;

	public function __construct(
		int $siteId,
		string $bookingNumber,
		string $bookingKind,
		string $attendeeName,
		string $attendeeEmail,
		int $totalMinor = 0,
		string $currencyCode = 'USD',
		?int $userId = null,
	) {
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$this->siteId = $siteId;
		$this->bookingNumber = strtoupper(trim($bookingNumber));
		$this->bookingKind = $bookingKind;
		$this->attendeeName = trim($attendeeName);
		$this->attendeeEmail = strtolower(trim($attendeeEmail));
		$this->totalMinor = max(0, $totalMinor);
		$this->currencyCode = strtoupper(trim($currencyCode));
		$this->userId = $userId;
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

	public function getBookingNumber(): string
	{
		return $this->bookingNumber;
	}

	public function getBookingKind(): string
	{
		return $this->bookingKind;
	}

	public function getEventId(): ?int
	{
		return $this->eventId;
	}

	public function setEventId(?int $eventId): self
	{
		$this->eventId = $eventId;

		return $this;
	}

	public function getOccurrenceId(): ?int
	{
		return $this->occurrenceId;
	}

	public function setOccurrenceId(?int $occurrenceId): self
	{
		$this->occurrenceId = $occurrenceId;

		return $this;
	}

	public function getResourceId(): ?int
	{
		return $this->resourceId;
	}

	public function setResourceId(?int $resourceId): self
	{
		$this->resourceId = $resourceId;

		return $this;
	}

	public function getSlotStartAt(): ?\DateTimeImmutable
	{
		return $this->slotStartAt;
	}

	public function setSlotStartAt(?\DateTimeImmutable $slotStartAt): self
	{
		$this->slotStartAt = $slotStartAt?->setTimezone(new \DateTimeZone('UTC'));

		return $this;
	}

	public function getSlotEndAt(): ?\DateTimeImmutable
	{
		return $this->slotEndAt;
	}

	public function setSlotEndAt(?\DateTimeImmutable $slotEndAt): self
	{
		$this->slotEndAt = $slotEndAt?->setTimezone(new \DateTimeZone('UTC'));

		return $this;
	}

	public function getUserId(): ?int
	{
		return $this->userId;
	}

	public function getAttendeeName(): string
	{
		return $this->attendeeName;
	}

	public function setAttendeeName(string $name): self
	{
		$this->attendeeName = trim($name);

		return $this;
	}

	public function getAttendeeEmail(): string
	{
		return $this->attendeeEmail;
	}

	public function setAttendeeEmail(string $email): self
	{
		$this->attendeeEmail = strtolower(trim($email));

		return $this;
	}

	public function getAttendeePhone(): ?string
	{
		return $this->attendeePhone;
	}

	public function setAttendeePhone(?string $phone): self
	{
		$this->attendeePhone = null !== $phone ? trim($phone) : null;

		return $this;
	}

	public function getState(): string
	{
		return $this->state;
	}

	public function setState(string $state): self
	{
		$this->state = $state;
		$this->updatedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

		return $this;
	}

	public function getTotalMinor(): int
	{
		return $this->totalMinor;
	}

	public function setTotalMinor(int $totalMinor): self
	{
		$this->totalMinor = max(0, $totalMinor);

		return $this;
	}

	public function getDepositDueMinor(): int
	{
		return $this->depositDueMinor;
	}

	public function setDepositDueMinor(int $depositDueMinor): self
	{
		$this->depositDueMinor = max(0, $depositDueMinor);

		return $this;
	}

	public function getAmountPaidMinor(): int
	{
		return $this->amountPaidMinor;
	}

	public function setAmountPaidMinor(int $amountPaidMinor): self
	{
		$this->amountPaidMinor = max(0, $amountPaidMinor);

		return $this;
	}

	public function getBalanceDueMinor(): int
	{
		return max(0, $this->totalMinor - $this->amountPaidMinor);
	}

	public function getCurrencyCode(): string
	{
		return $this->currencyCode;
	}

	public function getEcommerceOrderId(): ?int
	{
		return $this->ecommerceOrderId;
	}

	public function setEcommerceOrderId(?int $orderId): self
	{
		$this->ecommerceOrderId = $orderId;

		return $this;
	}

	public function getBalanceOrderId(): ?int
	{
		return $this->balanceOrderId;
	}

	public function setBalanceOrderId(?int $orderId): self
	{
		$this->balanceOrderId = $orderId;

		return $this;
	}

	public function getGuestAccessTokenHash(): ?string
	{
		return $this->guestAccessTokenHash;
	}

	public function setGuestAccessTokenHash(?string $hash, ?\DateTimeImmutable $expiresAt = null): self
	{
		$this->guestAccessTokenHash = $hash;
		$this->guestAccessTokenExpiresAt = $expiresAt?->setTimezone(new \DateTimeZone('UTC'));

		return $this;
	}

	public function getGuestAccessTokenExpiresAt(): ?\DateTimeImmutable
	{
		return $this->guestAccessTokenExpiresAt;
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public function getCustomAnswersJson(): ?array
	{
		return $this->customAnswersJson;
	}

	/**
	 * @param array<string, mixed>|null $answers
	 */
	public function setCustomAnswersJson(?array $answers): self
	{
		$this->customAnswersJson = $answers;

		return $this;
	}

	public function getNotes(): ?string
	{
		return $this->notes;
	}

	public function setNotes(?string $notes): self
	{
		$this->notes = $notes;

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
}
