<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCatalog\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\Extension\EcommerceCatalog\Repository\ProductVariantRepository;
use iikiti\Extension\EcommerceCore\Money\Money;

#[ORM\Entity(repositoryClass: ProductVariantRepository::class)]
#[ORM\Table(name: 'ecommerce_product_variants')]
#[ORM\UniqueConstraint(name: 'uniq_ecom_variant_site_sku', columns: ['site_id', 'sku'])]
#[ORM\Index(name: 'idx_ecom_variant_product', columns: ['site_id', 'product_id'])]
class ProductVariant
{
	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	/** References object_identity(id) ON DELETE CASCADE. */
	#[ORM\Column(name: 'product_id', type: Types::BIGINT)]
	private int $productId;

	#[ORM\Column(name: 'sku', type: Types::STRING, length: 96)]
	private string $sku;

	#[ORM\Column(name: 'title', type: Types::STRING, length: 255)]
	private string $title = '';

	#[ORM\Column(name: 'is_default', type: Types::BOOLEAN)]
	private bool $isDefault = false;

	#[ORM\Column(name: 'price_minor', type: Types::BIGINT)]
	private int $priceMinor = 0;

	#[ORM\Column(name: 'compare_at_price_minor', type: Types::BIGINT, nullable: true)]
	private ?int $compareAtPriceMinor = null;

	#[ORM\Column(name: 'currency_code', type: Types::STRING, length: 3)]
	private string $currencyCode = 'USD';

	#[ORM\Column(name: 'weight_grams', type: Types::INTEGER, nullable: true)]
	private ?int $weightGrams = null;

	#[ORM\Column(name: 'track_inventory', type: Types::BOOLEAN)]
	private bool $trackInventory = true;

	#[ORM\Column(name: 'allow_backorder', type: Types::BOOLEAN)]
	private bool $allowBackorder = false;

	#[ORM\Column(name: 'tax_class_code', type: Types::STRING, length: 64)]
	private string $taxClassCode = 'standard';

	#[ORM\Column(name: 'enabled', type: Types::BOOLEAN)]
	private bool $enabled = true;

	#[ORM\Column(name: 'position', type: Types::INTEGER)]
	private int $position = 0;

	public function __construct(int $siteId, int $productId, string $sku, int $priceMinor, string $currencyCode = 'USD')
	{
		$this->siteId = $siteId;
		$this->productId = $productId;
		$this->sku = strtoupper(trim($sku));
		$money = new Money($priceMinor, $currencyCode);
		$this->priceMinor = $money->amountMinor;
		$this->currencyCode = $money->currencyCode;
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

	public function getSku(): string
	{
		return $this->sku;
	}

	public function getTitle(): string
	{
		return $this->title;
	}

	public function setTitle(string $title): self
	{
		$this->title = $title;

		return $this;
	}

	public function isDefault(): bool
	{
		return $this->isDefault;
	}

	public function setIsDefault(bool $isDefault): self
	{
		$this->isDefault = $isDefault;

		return $this;
	}

	public function getPrice(): Money
	{
		return new Money($this->priceMinor, $this->currencyCode);
	}

	public function setPrice(Money $money): self
	{
		$this->priceMinor = $money->amountMinor;
		$this->currencyCode = $money->currencyCode;

		return $this;
	}

	public function getCompareAtPriceMinor(): ?int
	{
		return $this->compareAtPriceMinor;
	}

	public function setCompareAtPriceMinor(?int $amountMinor): self
	{
		$this->compareAtPriceMinor = $amountMinor;

		return $this;
	}

	public function getWeightGrams(): ?int
	{
		return $this->weightGrams;
	}

	public function setWeightGrams(?int $weightGrams): self
	{
		$this->weightGrams = $weightGrams;

		return $this;
	}

	public function isTrackInventory(): bool
	{
		return $this->trackInventory;
	}

	public function setTrackInventory(bool $track): self
	{
		$this->trackInventory = $track;

		return $this;
	}

	public function isAllowBackorder(): bool
	{
		return $this->allowBackorder;
	}

	public function setAllowBackorder(bool $allow): self
	{
		$this->allowBackorder = $allow;

		return $this;
	}

	public function getTaxClassCode(): string
	{
		return $this->taxClassCode;
	}

	public function setTaxClassCode(string $code): self
	{
		$this->taxClassCode = trim($code);

		return $this;
	}

	public function isEnabled(): bool
	{
		return $this->enabled;
	}

	public function setEnabled(bool $enabled): self
	{
		$this->enabled = $enabled;

		return $this;
	}

	public function getPosition(): int
	{
		return $this->position;
	}

	public function setPosition(int $position): self
	{
		$this->position = $position;

		return $this;
	}
}
