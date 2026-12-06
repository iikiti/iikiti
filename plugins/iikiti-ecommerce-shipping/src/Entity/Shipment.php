<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceShipping\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ecommerce_shipments')]
#[ORM\Index(name: 'idx_ecom_shipment_order', columns: ['site_id', 'order_id'])]
class Shipment
{
	public const STATE_PENDING = 'pending';
	public const STATE_ALLOCATED = 'allocated';
	public const STATE_PACKED = 'packed';
	public const STATE_SHIPPED = 'shipped';
	public const STATE_IN_TRANSIT = 'in_transit';
	public const STATE_DELIVERED = 'delivered';
	public const STATE_CANCELLED = 'cancelled';
	public const STATE_RETURNED = 'returned';

	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	/** Scalar order_id to preserve acyclic DAG (no ORM association to Checkout\Entity\Order). */
	#[ORM\Column(name: 'order_id', type: Types::BIGINT)]
	private int $orderId;

	#[ORM\Column(name: 'warehouse_id', type: Types::BIGINT, nullable: true)]
	private ?int $warehouseId = null;

	#[ORM\Column(name: 'carrier_code', type: Types::STRING, length: 64, nullable: true)]
	private ?string $carrierCode = null;

	#[ORM\Column(name: 'tracking_number', type: Types::STRING, length: 191, nullable: true)]
	private ?string $trackingNumber = null;

	#[ORM\Column(name: 'state', type: Types::STRING, length: 32)]
	private string $state = self::STATE_PENDING;

	#[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	public function __construct(int $siteId, int $orderId, ?int $warehouseId = null)
	{
		$this->siteId = $siteId;
		$this->orderId = $orderId;
		$this->warehouseId = $warehouseId;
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

	public function getOrderId(): int
	{
		return $this->orderId;
	}

	public function getWarehouseId(): ?int
	{
		return $this->warehouseId;
	}

	public function getCarrierCode(): ?string
	{
		return $this->carrierCode;
	}

	public function setCarrierCode(?string $carrierCode): self
	{
		$this->carrierCode = $carrierCode;

		return $this;
	}

	public function getTrackingNumber(): ?string
	{
		return $this->trackingNumber;
	}

	public function setTrackingNumber(?string $trackingNumber): self
	{
		$this->trackingNumber = $trackingNumber;

		return $this;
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

	public function getCreatedAt(): \DateTimeImmutable
	{
		return $this->createdAt;
	}
}
