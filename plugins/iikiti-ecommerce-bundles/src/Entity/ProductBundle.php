<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceBundles\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ecommerce_bundles')]
#[ORM\UniqueConstraint(name: 'uniq_ecom_bundle_site_variant', columns: ['site_id', 'variant_id'])]
#[ORM\Index(name: 'idx_ecom_bundle_site_product', columns: ['site_id', 'product_id'])]
#[ORM\Index(name: 'idx_ecom_bundle_site_enabled', columns: ['site_id', 'enabled'])]
class ProductBundle
{
	public const TYPE_FIXED_KIT = 'fixed_kit';
	public const TYPE_MIX_AND_MATCH = 'mix_and_match';

	public const PRICING_FIXED_PRICE = 'fixed_price';
	public const PRICING_COMPONENT_SUM_PERCENT_OFF = 'component_sum_percent_off';
	public const PRICING_COMPONENT_SUM_FIXED_OFF = 'component_sum_fixed_off';

	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	/** References object_identity(id) ON DELETE CASCADE. Must be Product::KIND_BUNDLE. */
	#[ORM\Column(name: 'product_id', type: Types::BIGINT)]
	private int $productId;

	/** References ecommerce_product_variants(id) ON DELETE CASCADE. */
	#[ORM\Column(name: 'variant_id', type: Types::BIGINT)]
	private int $variantId;

	#[ORM\Column(name: 'bundle_type', type: Types::STRING, length: 32)]
	private string $bundleType = self::TYPE_FIXED_KIT;

	#[ORM\Column(name: 'pricing_mode', type: Types::STRING, length: 32)]
	private string $pricingMode = self::PRICING_FIXED_PRICE;

	#[ORM\Column(name: 'discount_bps', type: Types::INTEGER)]
	private int $discountBps = 0;

	#[ORM\Column(name: 'discount_minor', type: Types::BIGINT)]
	private int $discountMinor = 0;

	#[ORM\Column(name: 'min_total_items', type: Types::INTEGER, nullable: true)]
	private ?int $minTotalItems = null;

	#[ORM\Column(name: 'max_total_items', type: Types::INTEGER, nullable: true)]
	private ?int $maxTotalItems = null;

	#[ORM\Column(name: 'enabled', type: Types::BOOLEAN)]
	private bool $enabled = true;

	#[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	#[ORM\Column(name: 'updated_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $updatedAt;

	public function __construct(
		int $siteId,
		int $productId,
		int $variantId,
		string $bundleType = self::TYPE_FIXED_KIT,
		string $pricingMode = self::PRICING_FIXED_PRICE,
	) {
		$this->siteId = $siteId;
		$this->productId = $productId;
		$this->variantId = $variantId;
		$this->setBundleType($bundleType);
		$this->setPricingMode($pricingMode);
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

	public function getProductId(): int
	{
		return $this->productId;
	}

	public function getVariantId(): int
	{
		return $this->variantId;
	}

	public function getBundleType(): string
	{
		return $this->bundleType;
	}

	public function setBundleType(string $bundleType): self
	{
		if (!in_array($bundleType, [self::TYPE_FIXED_KIT, self::TYPE_MIX_AND_MATCH], true)) {
			throw new \InvalidArgumentException(sprintf('Invalid bundle type "%s".', $bundleType));
		}
		$this->bundleType = $bundleType;
		$this->touch();

		return $this;
	}

	public function getPricingMode(): string
	{
		return $this->pricingMode;
	}

	public function setPricingMode(string $pricingMode): self
	{
		if (!in_array($pricingMode, [
			self::PRICING_FIXED_PRICE,
			self::PRICING_COMPONENT_SUM_PERCENT_OFF,
			self::PRICING_COMPONENT_SUM_FIXED_OFF,
		], true)) {
			throw new \InvalidArgumentException(sprintf('Invalid bundle pricing mode "%s".', $pricingMode));
		}
		$this->pricingMode = $pricingMode;
		$this->touch();

		return $this;
	}

	public function getDiscountBps(): int
	{
		return $this->discountBps;
	}

	public function setDiscountBps(int $discountBps): self
	{
		$this->discountBps = max(0, min(10000, $discountBps));
		$this->touch();

		return $this;
	}

	public function getDiscountMinor(): int
	{
		return $this->discountMinor;
	}

	public function setDiscountMinor(int $discountMinor): self
	{
		$this->discountMinor = max(0, $discountMinor);
		$this->touch();

		return $this;
	}

	public function getMinTotalItems(): ?int
	{
		return $this->minTotalItems;
	}

	public function setMinTotalItems(?int $minTotalItems): self
	{
		$this->minTotalItems = null !== $minTotalItems ? max(0, $minTotalItems) : null;
		$this->touch();

		return $this;
	}

	public function getMaxTotalItems(): ?int
	{
		return $this->maxTotalItems;
	}

	public function setMaxTotalItems(?int $maxTotalItems): self
	{
		$this->maxTotalItems = null !== $maxTotalItems ? max(0, $maxTotalItems) : null;
		$this->touch();

		return $this;
	}

	public function isEnabled(): bool
	{
		return $this->enabled;
	}

	public function setEnabled(bool $enabled): self
	{
		$this->enabled = $enabled;
		$this->touch();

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

	public function touch(): void
	{
		$this->updatedAt = new \DateTimeImmutable();
	}

	/**
	 * @return array<string, mixed>
	 */
	public function toArray(): array
	{
		return [
			'id' => $this->id,
			'siteId' => $this->siteId,
			'productId' => $this->productId,
			'variantId' => $this->variantId,
			'bundleType' => $this->bundleType,
			'pricingMode' => $this->pricingMode,
			'discountBps' => $this->discountBps,
			'discountMinor' => $this->discountMinor,
			'minTotalItems' => $this->minTotalItems,
			'maxTotalItems' => $this->maxTotalItems,
			'enabled' => $this->enabled,
			'createdAt' => $this->createdAt->format(\DateTimeInterface::ATOM),
			'updatedAt' => $this->updatedAt->format(\DateTimeInterface::ATOM),
		];
	}
}
