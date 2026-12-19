<?php

declare(strict_types=1);

namespace iikiti\Extension\Events\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'events_capacity_holds')]
#[ORM\Index(name: 'idx_evt_holds_status_expires', columns: ['status', 'expires_at'])]
#[ORM\Index(name: 'idx_evt_holds_resource_slot', columns: ['site_id', 'resource_id', 'slot_start_at', 'slot_end_at'])]
class CapacityHold
{
	public const string KIND_TICKET_TIER = 'ticket_tier';
	public const string KIND_RESOURCE_SLOT = 'resource_slot';

	public const string STATUS_ACTIVE = 'active';
	public const string STATUS_COMMITTED = 'committed';
	public const string STATUS_RELEASED = 'released';
	public const string STATUS_EXPIRED = 'expired';

	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'hold_kind', type: Types::STRING, length: 32)]
	private string $holdKind;

	#[ORM\Column(name: 'occurrence_id', type: Types::BIGINT, nullable: true)]
	private ?int $occurrenceId = null;

	#[ORM\Column(name: 'tier_id', type: Types::BIGINT, nullable: true)]
	private ?int $tierId = null;

	#[ORM\Column(name: 'resource_id', type: Types::BIGINT, nullable: true)]
	private ?int $resourceId = null;

	#[ORM\Column(name: 'slot_start_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $slotStartAt = null;

	#[ORM\Column(name: 'slot_end_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $slotEndAt = null;

	#[ORM\Column(name: 'quantity', type: Types::INTEGER)]
	private int $quantity;

	#[ORM\Column(name: 'owner_token_hash', type: Types::STRING, length: 64)]
	private string $ownerTokenHash;

	#[ORM\Column(name: 'booking_id', type: Types::BIGINT, nullable: true)]
	private ?int $bookingId = null;

	#[ORM\Column(name: 'status', type: Types::STRING, length: 16)]
	private string $status = self::STATUS_ACTIVE;

	#[ORM\Column(name: 'expires_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $expiresAt;

	#[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	public function __construct(
		int $siteId,
		string $holdKind,
		int $quantity,
		string $ownerTokenHash,
		\DateTimeImmutable $expiresAt,
		?int $occurrenceId = null,
		?int $tierId = null,
		?int $resourceId = null,
		?\DateTimeImmutable $slotStartAt = null,
		?\DateTimeImmutable $slotEndAt = null,
	) {
		$this->siteId = $siteId;
		$this->holdKind = $holdKind;
		$this->quantity = max(1, $quantity);
		$this->ownerTokenHash = $ownerTokenHash;
		$this->expiresAt = $expiresAt->setTimezone(new \DateTimeZone('UTC'));
		$this->createdAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$this->occurrenceId = $occurrenceId;
		$this->tierId = $tierId;
		$this->resourceId = $resourceId;
		$this->slotStartAt = $slotStartAt?->setTimezone(new \DateTimeZone('UTC'));
		$this->slotEndAt = $slotEndAt?->setTimezone(new \DateTimeZone('UTC'));
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getSiteId(): int
	{
		return $this->siteId;
	}

	public function getHoldKind(): string
	{
		return $this->holdKind;
	}

	public function getOccurrenceId(): ?int
	{
		return $this->occurrenceId;
	}

	public function getTierId(): ?int
	{
		return $this->tierId;
	}

	public function getResourceId(): ?int
	{
		return $this->resourceId;
	}

	public function getSlotStartAt(): ?\DateTimeImmutable
	{
		return $this->slotStartAt;
	}

	public function getSlotEndAt(): ?\DateTimeImmutable
	{
		return $this->slotEndAt;
	}

	public function getQuantity(): int
	{
		return $this->quantity;
	}

	public function getOwnerTokenHash(): string
	{
		return $this->ownerTokenHash;
	}

	public function getBookingId(): ?int
	{
		return $this->bookingId;
	}

	public function setBookingId(?int $bookingId): self
	{
		$this->bookingId = $bookingId;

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

	public function getExpiresAt(): \DateTimeImmutable
	{
		return $this->expiresAt;
	}

	public function getCreatedAt(): \DateTimeImmutable
	{
		return $this->createdAt;
	}
}
