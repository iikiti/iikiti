<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceBundles\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ecommerce_order_bundle_snapshots')]
#[ORM\Index(name: 'idx_ecom_order_bundle_order', columns: ['site_id', 'order_id'])]
#[ORM\Index(name: 'idx_ecom_order_bundle_item', columns: ['order_item_id'])]
class OrderBundleSnapshot
{
	public const STATE_RESERVED = 'reserved';
	public const STATE_DEDUCTED = 'deducted';
	public const STATE_RESTOCKED = 'restocked';

	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'order_id', type: Types::BIGINT)]
	private int $orderId;

	#[ORM\Column(name: 'order_item_id', type: Types::BIGINT)]
	private int $orderItemId;

	#[ORM\Column(name: 'bundle_id', type: Types::BIGINT)]
	private int $bundleId;

	#[ORM\Column(name: 'bundle_variant_id', type: Types::BIGINT)]
	private int $bundleVariantId;

	#[ORM\Column(name: 'bundle_quantity', type: Types::INTEGER)]
	private int $bundleQuantity;

	/** @var list<array<string, mixed>> */
	#[ORM\Column(name: 'components_json', type: Types::JSON)]
	private array $components = [];

	#[ORM\Column(name: 'inventory_state', type: Types::STRING, length: 32)]
	private string $inventoryState = self::STATE_RESERVED;

	#[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	#[ORM\Column(name: 'updated_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $updatedAt;

	/**
	 * @param list<array<string, mixed>> $components
	 */
	public function __construct(
		int $siteId,
		int $orderId,
		int $orderItemId,
		int $bundleId,
		int $bundleVariantId,
		int $bundleQuantity,
		array $components,
		string $inventoryState = self::STATE_RESERVED,
	) {
		$this->siteId = $siteId;
		$this->orderId = $orderId;
		$this->orderItemId = $orderItemId;
		$this->bundleId = $bundleId;
		$this->bundleVariantId = $bundleVariantId;
		$this->bundleQuantity = max(1, $bundleQuantity);
		$this->components = $components;
		$this->inventoryState = $inventoryState;
		$now = new \DateTimeImmutable();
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

	public function getOrderId(): int
	{
		return $this->orderId;
	}

	public function getOrderItemId(): int
	{
		return $this->orderItemId;
	}

	public function getBundleId(): int
	{
		return $this->bundleId;
	}

	public function getBundleVariantId(): int
	{
		return $this->bundleVariantId;
	}

	public function getBundleQuantity(): int
	{
		return $this->bundleQuantity;
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	public function getComponents(): array
	{
		return $this->components;
	}

	public function getInventoryState(): string
	{
		return $this->inventoryState;
	}

	public function setInventoryState(string $inventoryState): self
	{
		if (!in_array($inventoryState, [self::STATE_RESERVED, self::STATE_DEDUCTED, self::STATE_RESTOCKED], true)) {
			throw new \InvalidArgumentException(sprintf('Invalid snapshot inventory state "%s".', $inventoryState));
		}
		$this->inventoryState = $inventoryState;
		$this->updatedAt = new \DateTimeImmutable();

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
