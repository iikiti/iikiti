<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCheckout\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ecommerce_cart_items')]
#[ORM\Index(name: 'idx_ecom_cart_item_cart', columns: ['cart_id'])]
class CartItem
{
	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'cart_id', type: Types::BIGINT)]
	private int $cartId;

	#[ORM\Column(name: 'variant_id', type: Types::BIGINT)]
	private int $variantId;

	#[ORM\Column(name: 'quantity', type: Types::INTEGER)]
	private int $quantity;

	#[ORM\Column(name: 'unit_price_minor', type: Types::BIGINT)]
	private int $unitPriceMinor;

	public function __construct(int $cartId, int $variantId, int $quantity, int $unitPriceMinor)
	{
		if ($quantity < 1) {
			throw new \InvalidArgumentException('Cart item quantity must be >= 1.');
		}
		$this->cartId = $cartId;
		$this->variantId = $variantId;
		$this->quantity = $quantity;
		$this->unitPriceMinor = max(0, $unitPriceMinor);
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getCartId(): int
	{
		return $this->cartId;
	}

	public function getVariantId(): int
	{
		return $this->variantId;
	}

	public function getQuantity(): int
	{
		return $this->quantity;
	}

	public function setQuantity(int $quantity): self
	{
		if ($quantity < 1) {
			throw new \InvalidArgumentException('Cart item quantity must be >= 1.');
		}
		$this->quantity = $quantity;

		return $this;
	}

	public function getUnitPriceMinor(): int
	{
		return $this->unitPriceMinor;
	}

	public function setUnitPriceMinor(int $unitPriceMinor): self
	{
		$this->unitPriceMinor = max(0, $unitPriceMinor);

		return $this;
	}
}
