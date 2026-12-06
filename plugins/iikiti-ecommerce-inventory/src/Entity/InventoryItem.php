<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceInventory\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ecommerce_inventory_items')]
#[ORM\UniqueConstraint(name: 'uniq_ecom_inv_warehouse_variant', columns: ['warehouse_id', 'variant_id'])]
#[ORM\Index(name: 'idx_ecom_inv_site_variant', columns: ['site_id', 'variant_id'])]
class InventoryItem
{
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

	#[ORM\Column(name: 'on_hand', type: Types::INTEGER)]
	private int $onHand = 0;

	#[ORM\Column(name: 'reserved', type: Types::INTEGER)]
	private int $reserved = 0;

	#[ORM\Column(name: 'low_stock_threshold', type: Types::INTEGER)]
	private int $lowStockThreshold = 5;

	public function __construct(int $siteId, int $warehouseId, int $variantId, int $onHand = 0)
	{
		$this->siteId = $siteId;
		$this->warehouseId = $warehouseId;
		$this->variantId = $variantId;
		$this->onHand = max(0, $onHand);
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

	public function getOnHand(): int
	{
		return $this->onHand;
	}

	public function getReserved(): int
	{
		return $this->reserved;
	}

	public function getAvailable(): int
	{
		return max(0, $this->onHand - $this->reserved);
	}

	public function adjustOnHand(int $delta): self
	{
		$next = $this->onHand + $delta;
		if ($next < 0) {
			throw new \DomainException('Inventory on-hand quantity cannot be negative.');
		}
		$this->onHand = $next;

		return $this;
	}

	public function reserve(int $quantity): self
	{
		if ($quantity <= 0 || $quantity > $this->getAvailable()) {
			throw new \DomainException('Insufficient available stock for reservation.');
		}
		$this->reserved += $quantity;

		return $this;
	}

	public function releaseReservation(int $quantity): self
	{
		$this->reserved = max(0, $this->reserved - max(0, $quantity));

		return $this;
	}

	public function getLowStockThreshold(): int
	{
		return $this->lowStockThreshold;
	}
}
