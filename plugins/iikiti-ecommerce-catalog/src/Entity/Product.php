<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCatalog\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\CMS\Entity\Attribute\DbObjectDiscriminator;
use iikiti\CMS\Entity\DbObject;
use iikiti\Extension\EcommerceCatalog\Repository\ProductRepository;

#[ORM\Entity(repositoryClass: ProductRepository::class)]
#[DbObjectDiscriminator('product')]
class Product extends DbObject
{
	public const SITE_SPECIFIC = true;

	public const KIND_SIMPLE = 'simple';
	public const KIND_CONFIGURABLE = 'configurable';
	public const KIND_VIRTUAL_DOWNLOADABLE = 'virtual_downloadable';
	public const KIND_BUNDLE = 'bundle';

	#[ORM\Column(name: 'ecom_product_kind', type: Types::STRING, length: 32, nullable: true)]
	private ?string $productKind = self::KIND_SIMPLE;

	#[ORM\Column(name: 'ecom_slug', type: Types::STRING, length: 191, nullable: true)]
	private ?string $slug = null;

	#[ORM\Column(name: 'ecom_tax_category_code', type: Types::STRING, length: 64, nullable: true)]
	private ?string $taxCategoryCode = 'standard';

	#[ORM\Column(name: 'ecom_featured_asset_id', type: Types::BIGINT, nullable: true)]
	private ?int $featuredAssetId = null;

	#[ORM\Column(name: 'ecom_min_price_minor', type: Types::BIGINT, nullable: true)]
	private ?int $minPriceMinor = null;

	#[ORM\Column(name: 'ecom_max_price_minor', type: Types::BIGINT, nullable: true)]
	private ?int $maxPriceMinor = null;

	#[ORM\Column(name: 'ecom_base_currency', type: Types::STRING, length: 3, nullable: true)]
	private ?string $baseCurrency = 'USD';

	public function getProductKind(): string
	{
		return $this->productKind ?? self::KIND_SIMPLE;
	}

	public function setProductKind(string $kind): self
	{
		if (!in_array($kind, [self::KIND_SIMPLE, self::KIND_CONFIGURABLE, self::KIND_VIRTUAL_DOWNLOADABLE, self::KIND_BUNDLE], true)) {
			throw new \InvalidArgumentException(sprintf('Invalid product kind "%s".', $kind));
		}
		$this->productKind = $kind;

		return $this;
	}

	public function getSlug(): ?string
	{
		return $this->slug;
	}

	public function setSlug(string $slug): self
	{
		$this->slug = strtolower(trim($slug));

		return $this;
	}

	public function getTaxCategoryCode(): string
	{
		return $this->taxCategoryCode ?? 'standard';
	}

	public function setTaxCategoryCode(?string $code): self
	{
		$this->taxCategoryCode = null !== $code ? trim($code) : null;

		return $this;
	}

	public function getFeaturedAssetId(): ?int
	{
		return $this->featuredAssetId;
	}

	public function setFeaturedAssetId(?int $assetId): self
	{
		$this->featuredAssetId = $assetId;

		return $this;
	}

	public function getMinPriceMinor(): ?int
	{
		return $this->minPriceMinor;
	}

	public function setMinPriceMinor(?int $amountMinor): self
	{
		$this->minPriceMinor = $amountMinor;

		return $this;
	}

	public function getMaxPriceMinor(): ?int
	{
		return $this->maxPriceMinor;
	}

	public function setMaxPriceMinor(?int $amountMinor): self
	{
		$this->maxPriceMinor = $amountMinor;

		return $this;
	}

	public function getBaseCurrency(): string
	{
		return $this->baseCurrency ?? 'USD';
	}

	public function setBaseCurrency(string $currency): self
	{
		$this->baseCurrency = strtoupper(trim($currency));

		return $this;
	}
}
