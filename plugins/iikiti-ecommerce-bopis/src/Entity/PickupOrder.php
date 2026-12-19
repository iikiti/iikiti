<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceBopis\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ecommerce_bopis_pickups')]
#[ORM\UniqueConstraint(name: 'uniq_ecom_bopis_pickup_site_order', columns: ['site_id', 'order_id'])]
#[ORM\Index(name: 'idx_ecom_bopis_pickup_site_loc_state', columns: ['site_id', 'business_location_id', 'state'])]
#[ORM\Index(name: 'idx_ecom_bopis_pickup_site_loc_window', columns: ['site_id', 'business_location_id', 'pickup_window_start'])]
#[ORM\Index(name: 'idx_ecom_bopis_pickup_state_expires', columns: ['state', 'expires_at'])]
class PickupOrder
{
	public const STATE_PENDING = 'pending';
	public const STATE_PREPARING = 'preparing';
	public const STATE_READY_FOR_PICKUP = 'ready_for_pickup';
	public const STATE_PICKED_UP = 'picked_up';
	public const STATE_EXPIRED = 'expired';
	public const STATE_CANCELLED = 'cancelled';

	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'order_id', type: Types::BIGINT)]
	private int $orderId;

	#[ORM\Column(name: 'order_number', type: Types::STRING, length: 64)]
	private string $orderNumber;

	#[ORM\Column(name: 'business_location_id', type: Types::BIGINT)]
	private int $businessLocationId;

	#[ORM\Column(name: 'warehouse_id', type: Types::BIGINT)]
	private int $warehouseId;

	#[ORM\Column(name: 'state', type: Types::STRING, length: 32)]
	private string $state = self::STATE_PENDING;

	#[ORM\Column(name: 'pickup_window_start', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $pickupWindowStart;

	#[ORM\Column(name: 'pickup_window_end', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $pickupWindowEnd;

	/** SHA-256 hash of 8-char Crockford Base32 pickup verification code. */
	#[ORM\Column(name: 'pickup_code_hash', type: Types::STRING, length: 64)]
	private string $pickupCodeHash;

	#[ORM\Column(name: 'pickup_person_name', type: Types::STRING, length: 191, nullable: true)]
	private ?string $pickupPersonName = null;

	#[ORM\Column(name: 'pickup_person_email', type: Types::STRING, length: 191)]
	private string $pickupPersonEmail;

	#[ORM\Column(name: 'ready_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $readyAt = null;

	#[ORM\Column(name: 'expires_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $expiresAt = null;

	#[ORM\Column(name: 'picked_up_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $pickedUpAt = null;

	#[ORM\Column(name: 'handed_over_by_user_id', type: Types::BIGINT, nullable: true)]
	private ?int $handedOverByUserId = null;

	#[ORM\Column(name: 'notes', type: Types::TEXT, nullable: true)]
	private ?string $notes = null;

	#[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	public function __construct(
		int $siteId,
		int $orderId,
		string $orderNumber,
		int $businessLocationId,
		int $warehouseId,
		\DateTimeImmutable $pickupWindowStart,
		\DateTimeImmutable $pickupWindowEnd,
		string $pickupCodeHash,
		string $pickupPersonEmail,
		?string $pickupPersonName = null,
	) {
		$this->siteId = $siteId;
		$this->orderId = $orderId;
		$this->orderNumber = trim($orderNumber);
		$this->businessLocationId = $businessLocationId;
		$this->warehouseId = $warehouseId;
		$this->pickupWindowStart = $pickupWindowStart;
		$this->pickupWindowEnd = $pickupWindowEnd;
		$this->pickupCodeHash = $pickupCodeHash;
		$this->pickupPersonEmail = strtolower(trim($pickupPersonEmail));
		$this->pickupPersonName = null !== $pickupPersonName && '' !== trim($pickupPersonName) ? trim($pickupPersonName) : null;
		$this->createdAt = new \DateTimeImmutable();
	}

	public function getId(): ?int
	{
		return null !== $this->id ? (int) $this->id : null;
	}

	public function getSiteId(): int
	{
		return (int) $this->siteId;
	}

	public function getOrderId(): int
	{
		return (int) $this->orderId;
	}

	public function getOrderNumber(): string
	{
		return $this->orderNumber;
	}

	public function getBusinessLocationId(): int
	{
		return (int) $this->businessLocationId;
	}

	public function getWarehouseId(): int
	{
		return (int) $this->warehouseId;
	}

	public function getState(): string
	{
		return $this->state;
	}

	public function setState(string $state): self
	{
		$this->state = $state;

		return $this;
	}

	public function getPickupWindowStart(): \DateTimeImmutable
	{
		return $this->pickupWindowStart;
	}

	public function getPickupWindowEnd(): \DateTimeImmutable
	{
		return $this->pickupWindowEnd;
	}

	public function getPickupCodeHash(): string
	{
		return $this->pickupCodeHash;
	}

	public function getPickupPersonName(): ?string
	{
		return $this->pickupPersonName;
	}

	public function getPickupPersonEmail(): string
	{
		return $this->pickupPersonEmail;
	}

	public function getReadyAt(): ?\DateTimeImmutable
	{
		return $this->readyAt;
	}

	public function setReadyAt(?\DateTimeImmutable $readyAt): self
	{
		$this->readyAt = $readyAt;

		return $this;
	}

	public function getExpiresAt(): ?\DateTimeImmutable
	{
		return $this->expiresAt;
	}

	public function setExpiresAt(?\DateTimeImmutable $expiresAt): self
	{
		$this->expiresAt = $expiresAt;

		return $this;
	}

	public function getPickedUpAt(): ?\DateTimeImmutable
	{
		return $this->pickedUpAt;
	}

	public function setPickedUpAt(?\DateTimeImmutable $pickedUpAt): self
	{
		$this->pickedUpAt = $pickedUpAt;

		return $this;
	}

	public function getHandedOverByUserId(): ?int
	{
		return null !== $this->handedOverByUserId ? (int) $this->handedOverByUserId : null;
	}

	public function setHandedOverByUserId(?int $userId): self
	{
		$this->handedOverByUserId = $userId;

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

	/**
	 * Safe serialization for admin queue responses (never exposes pickupCodeHash).
	 *
	 * @return array<string, mixed>
	 */
	public function toPublicArray(): array
	{
		return [
			'id' => $this->getId(),
			'orderId' => $this->getOrderId(),
			'orderNumber' => $this->getOrderNumber(),
			'businessLocationId' => $this->getBusinessLocationId(),
			'warehouseId' => $this->getWarehouseId(),
			'state' => $this->getState(),
			'pickupWindowStart' => $this->pickupWindowStart->format(\DateTimeInterface::ATOM),
			'pickupWindowEnd' => $this->pickupWindowEnd->format(\DateTimeInterface::ATOM),
			'pickupPersonName' => $this->pickupPersonName,
			'readyAt' => $this->readyAt?->format(\DateTimeInterface::ATOM),
			'expiresAt' => $this->expiresAt?->format(\DateTimeInterface::ATOM),
			'pickedUpAt' => $this->pickedUpAt?->format(\DateTimeInterface::ATOM),
			'notes' => $this->notes,
			'createdAt' => $this->createdAt->format(\DateTimeInterface::ATOM),
		];
	}
}
