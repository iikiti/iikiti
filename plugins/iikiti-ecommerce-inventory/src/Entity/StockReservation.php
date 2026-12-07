<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceInventory\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ecommerce_stock_reservations')]
#[ORM\Index(name: 'idx_ecom_res_expiry', columns: ['status', 'expires_at'])]
class StockReservation
{
	public const STATUS_ACTIVE = 'active';
	public const STATUS_COMMITTED = 'committed';
	public const STATUS_RELEASED = 'released';
	public const STATUS_EXPIRED = 'expired';

	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'warehouse_id', type: Types::BIGINT)]
	private int $warehouseId;

	#[ORM\Column(name: 'variant_id', type: Types::BIGINT)]
	private int $variantId;

	#[ORM\Column(name: 'quantity', type: Types::INTEGER)]
	private int $quantity;

	#[ORM\Column(name: 'owner_type', type: Types::STRING, length: 32)]
	private string $ownerType;

	#[ORM\Column(name: 'owner_id', type: Types::BIGINT)]
	private int $ownerId;

	#[ORM\Column(name: 'status', type: Types::STRING, length: 32)]
	private string $status = self::STATUS_ACTIVE;

	#[ORM\Column(name: 'expires_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $expiresAt;

	#[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	public function __construct(
		int $siteId,
		int $warehouseId,
		int $variantId,
		int $quantity,
		string $ownerType,
		int $ownerId,
		\DateTimeImmutable $expiresAt,
	) {
		if ($quantity <= 0) {
			throw new \InvalidArgumentException('Reservation quantity must be positive.');
		}
		$this->siteId = $siteId;
		$this->warehouseId = $warehouseId;
		$this->variantId = $variantId;
		$this->quantity = $quantity;
		$this->ownerType = substr(trim($ownerType), 0, 32);
		$this->ownerId = $ownerId;
		$this->expiresAt = $expiresAt;
		$this->createdAt = new \DateTimeImmutable();
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getSiteId(): int
	{
		return $this->siteId;
	}

	public function getWarehouseId(): int
	{
		return $this->warehouseId;
	}

	public function getVariantId(): int
	{
		return $this->variantId;
	}

	public function getQuantity(): int
	{
		return $this->quantity;
	}

	public function getOwnerType(): string
	{
		return $this->ownerType;
	}

	public function getOwnerId(): int
	{
		return $this->ownerId;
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
