<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceWishlists\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ecommerce_wishlist_items')]
#[ORM\UniqueConstraint(name: 'uniq_ecom_wl_item', columns: ['wishlist_id', 'variant_id'])]
class WishlistItem
{
	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'wishlist_id', type: Types::BIGINT)]
	private int $wishlistId;

	#[ORM\Column(name: 'product_id', type: Types::BIGINT)]
	private int $productId;

	#[ORM\Column(name: 'variant_id', type: Types::BIGINT)]
	private int $variantId;

	#[ORM\Column(name: 'added_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $addedAt;

	public function __construct(int $wishlistId, int $productId, int $variantId)
	{
		$this->wishlistId = $wishlistId;
		$this->productId = $productId;
		$this->variantId = $variantId;
		$this->addedAt = new \DateTimeImmutable();
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getProductId(): int
	{
		return $this->productId;
	}

	public function getVariantId(): int
	{
		return $this->variantId;
	}
}
