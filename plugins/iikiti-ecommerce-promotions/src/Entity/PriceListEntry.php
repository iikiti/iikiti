<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommercePromotions\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ecommerce_price_list_entries')]
class PriceListEntry
{
	public const SCOPE_VARIANT = 'variant';
	public const SCOPE_PRODUCT = 'product';
	public const SCOPE_TAXONOMY_TERM = 'taxonomy_term';
	public const SCOPE_ALL = 'all';

	public const DISCOUNT_FIXED_UNIT_PRICE = 'fixed_unit_price';
	public const DISCOUNT_PERCENTAGE_OFF = 'percentage_off';

	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'price_list_id', type: Types::BIGINT)]
	private int $priceListId;

	#[ORM\Column(name: 'variant_id', type: Types::BIGINT, nullable: true)]
	private ?int $variantId = null;

	#[ORM\Column(name: 'scope_type', type: Types::STRING, length: 32)]
	private string $scopeType = self::SCOPE_VARIANT;

	#[ORM\Column(name: 'scope_id', type: Types::BIGINT, nullable: true)]
	private ?int $scopeId = null;

	#[ORM\Column(name: 'min_quantity', type: Types::INTEGER)]
	private int $minQuantity = 1;

	#[ORM\Column(name: 'max_quantity', type: Types::INTEGER, nullable: true)]
	private ?int $maxQuantity = null;

	#[ORM\Column(name: 'min_subtotal_minor', type: Types::BIGINT, nullable: true)]
	private ?int $minSubtotalMinor = null;

	#[ORM\Column(name: 'discount_type', type: Types::STRING, length: 32)]
	private string $discountType = self::DISCOUNT_FIXED_UNIT_PRICE;

	#[ORM\Column(name: 'unit_price_minor', type: Types::BIGINT, nullable: true)]
	private ?int $unitPriceMinor = null;

	#[ORM\Column(name: 'percentage_bps', type: Types::INTEGER, nullable: true)]
	private ?int $percentageBps = null;

	public function __construct(
		int $priceListId,
		string $scopeType = self::SCOPE_VARIANT,
		?int $scopeId = null,
		int $minQuantity = 1,
		?int $maxQuantity = null,
		?int $minSubtotalMinor = null,
		string $discountType = self::DISCOUNT_FIXED_UNIT_PRICE,
		?int $unitPriceMinor = null,
		?int $percentageBps = null,
	) {
		if (!in_array($scopeType, [self::SCOPE_VARIANT, self::SCOPE_PRODUCT, self::SCOPE_TAXONOMY_TERM, self::SCOPE_ALL], true)) {
			throw new \InvalidArgumentException(sprintf('Invalid scope_type "%s".', $scopeType));
		}
		if (!in_array($discountType, [self::DISCOUNT_FIXED_UNIT_PRICE, self::DISCOUNT_PERCENTAGE_OFF], true)) {
			throw new \InvalidArgumentException(sprintf('Invalid discount_type "%s".', $discountType));
		}
		if ($minQuantity < 1) {
			throw new \InvalidArgumentException('min_quantity must be >= 1.');
		}
		if (null !== $maxQuantity && $maxQuantity < $minQuantity) {
			throw new \InvalidArgumentException('max_quantity must be >= min_quantity.');
		}
		if (null !== $unitPriceMinor && $unitPriceMinor < 0) {
			throw new \InvalidArgumentException('unit_price_minor must be >= 0.');
		}
		if (null !== $percentageBps && ($percentageBps < 0 || $percentageBps > 10000)) {
			throw new \InvalidArgumentException('percentage_bps must be between 0 and 10000.');
		}

		$this->priceListId = $priceListId;
		$this->scopeType = $scopeType;
		$this->scopeId = $scopeId;
		$this->variantId = self::SCOPE_VARIANT === $scopeType ? $scopeId : null;
		$this->minQuantity = $minQuantity;
		$this->maxQuantity = $maxQuantity;
		$this->minSubtotalMinor = $minSubtotalMinor;
		$this->discountType = $discountType;
		$this->unitPriceMinor = $unitPriceMinor;
		$this->percentageBps = $percentageBps;
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getPriceListId(): int
	{
		return $this->priceListId;
	}

	public function getVariantId(): ?int
	{
		return $this->variantId;
	}

	public function getScopeType(): string
	{
		return $this->scopeType;
	}

	public function getScopeId(): ?int
	{
		return $this->scopeId;
	}

	public function getMinQuantity(): int
	{
		return $this->minQuantity;
	}

	public function getMaxQuantity(): ?int
	{
		return $this->maxQuantity;
	}

	public function getMinSubtotalMinor(): ?int
	{
		return $this->minSubtotalMinor;
	}

	public function getDiscountType(): string
	{
		return $this->discountType;
	}

	public function getUnitPriceMinor(): ?int
	{
		return $this->unitPriceMinor;
	}

	public function getPercentageBps(): ?int
	{
		return $this->percentageBps;
	}
}
