<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceInventory\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ecommerce_inventory_ledger')]
class InventoryLedgerEntry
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

	#[ORM\Column(name: 'delta', type: Types::INTEGER)]
	private int $delta;

	#[ORM\Column(name: 'reason', type: Types::STRING, length: 64)]
	private string $reason;

	#[ORM\Column(name: 'reference_type', type: Types::STRING, length: 64, nullable: true)]
	private ?string $referenceType;

	#[ORM\Column(name: 'reference_id', type: Types::BIGINT, nullable: true)]
	private ?int $referenceId;

	#[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	public function __construct(
		int $siteId,
		int $warehouseId,
		int $variantId,
		int $delta,
		string $reason,
		?string $referenceType = null,
		?int $referenceId = null,
	) {
		$this->siteId = $siteId;
		$this->warehouseId = $warehouseId;
		$this->variantId = $variantId;
		$this->delta = $delta;
		$this->reason = substr(trim($reason), 0, 64);
		$this->referenceType = null !== $referenceType ? substr(trim($referenceType), 0, 64) : null;
		$this->referenceId = $referenceId;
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

	public function getDelta(): int
	{
		return $this->delta;
	}

	public function getReason(): string
	{
		return $this->reason;
	}

	public function getReferenceType(): ?string
	{
		return $this->referenceType;
	}

	public function getReferenceId(): ?int
	{
		return $this->referenceId;
	}

	public function getCreatedAt(): \DateTimeImmutable
	{
		return $this->createdAt;
	}
}
