<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceBundles\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ecommerce_cart_bundle_selections')]
#[ORM\Index(name: 'idx_ecom_cart_bundle_cart', columns: ['site_id', 'cart_id'])]
#[ORM\Index(name: 'idx_ecom_cart_bundle_item', columns: ['cart_item_id'])]
class CartBundleSelection
{
	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'cart_id', type: Types::BIGINT)]
	private int $cartId;

	#[ORM\Column(name: 'cart_item_id', type: Types::BIGINT, nullable: true)]
	private ?int $cartItemId;

	#[ORM\Column(name: 'bundle_id', type: Types::BIGINT)]
	private int $bundleId;

	#[ORM\Column(name: 'bundle_variant_id', type: Types::BIGINT)]
	private int $bundleVariantId;

	#[ORM\Column(name: 'quantity', type: Types::INTEGER)]
	private int $quantity = 1;

	/** @var list<array{slotId: ?int, componentVariantId: int, quantityPerBundle: int}> */
	#[ORM\Column(name: 'selected_components_json', type: Types::JSON)]
	private array $selectedComponents = [];

	#[ORM\Column(name: 'unit_discount_minor', type: Types::BIGINT)]
	private int $unitDiscountMinor = 0;

	#[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	#[ORM\Column(name: 'updated_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $updatedAt;

	/**
	 * @param list<array{slotId: ?int, componentVariantId: int, quantityPerBundle: int}> $selectedComponents
	 */
	public function __construct(
		int $siteId,
		int $cartId,
		?int $cartItemId,
		int $bundleId,
		int $bundleVariantId,
		int $quantity,
		array $selectedComponents,
		int $unitDiscountMinor = 0,
	) {
		$this->siteId = $siteId;
		$this->cartId = $cartId;
		$this->cartItemId = $cartItemId;
		$this->bundleId = $bundleId;
		$this->bundleVariantId = $bundleVariantId;
		$this->quantity = max(1, $quantity);
		$this->selectedComponents = $selectedComponents;
		$this->unitDiscountMinor = max(0, $unitDiscountMinor);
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

	public function getCartId(): int
	{
		return $this->cartId;
	}

	public function getCartItemId(): ?int
	{
		return $this->cartItemId;
	}

	public function getBundleId(): int
	{
		return $this->bundleId;
	}

	public function getBundleVariantId(): int
	{
		return $this->bundleVariantId;
	}

	public function getQuantity(): int
	{
		return $this->quantity;
	}

	public function setQuantity(int $quantity): self
	{
		$this->quantity = max(1, $quantity);
		$this->updatedAt = new \DateTimeImmutable();

		return $this;
	}

	/**
	 * @return list<array{slotId: ?int, componentVariantId: int, quantityPerBundle: int}>
	 */
	public function getSelectedComponents(): array
	{
		return $this->selectedComponents;
	}

	/**
	 * @param list<array{slotId: ?int, componentVariantId: int, quantityPerBundle: int}> $selectedComponents
	 */
	public function setSelectedComponents(array $selectedComponents): self
	{
		$this->selectedComponents = $selectedComponents;
		$this->updatedAt = new \DateTimeImmutable();

		return $this;
	}

	public function getUnitDiscountMinor(): int
	{
		return $this->unitDiscountMinor;
	}

	public function setUnitDiscountMinor(int $unitDiscountMinor): self
	{
		$this->unitDiscountMinor = max(0, $unitDiscountMinor);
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
