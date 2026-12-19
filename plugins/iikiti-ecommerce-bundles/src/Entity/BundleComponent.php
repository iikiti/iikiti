<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceBundles\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ecommerce_bundle_components')]
#[ORM\Index(name: 'idx_ecom_bundle_comp_bundle', columns: ['bundle_id', 'position'])]
#[ORM\Index(name: 'idx_ecom_bundle_comp_slot', columns: ['slot_id'])]
#[ORM\Index(name: 'idx_ecom_bundle_comp_variant', columns: ['site_id', 'component_variant_id'])]
class BundleComponent
{
	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'bundle_id', type: Types::BIGINT)]
	private int $bundleId;

	#[ORM\Column(name: 'slot_id', type: Types::BIGINT, nullable: true)]
	private ?int $slotId;

	/** References ecommerce_product_variants(id) ON DELETE RESTRICT. Never a KIND_BUNDLE variant. */
	#[ORM\Column(name: 'component_variant_id', type: Types::BIGINT)]
	private int $componentVariantId;

	#[ORM\Column(name: 'quantity', type: Types::INTEGER)]
	private int $quantity = 1;

	#[ORM\Column(name: 'default_selected', type: Types::BOOLEAN)]
	private bool $defaultSelected = false;

	#[ORM\Column(name: 'price_override_minor', type: Types::BIGINT, nullable: true)]
	private ?int $priceOverrideMinor = null;

	#[ORM\Column(name: 'position', type: Types::INTEGER)]
	private int $position = 0;

	public function __construct(
		int $siteId,
		int $bundleId,
		int $componentVariantId,
		int $quantity = 1,
		?int $slotId = null,
		bool $defaultSelected = false,
		?int $priceOverrideMinor = null,
		int $position = 0,
	) {
		$this->siteId = $siteId;
		$this->bundleId = $bundleId;
		$this->componentVariantId = $componentVariantId;
		$this->quantity = max(1, $quantity);
		$this->slotId = $slotId;
		$this->defaultSelected = $defaultSelected;
		$this->priceOverrideMinor = null !== $priceOverrideMinor ? max(0, $priceOverrideMinor) : null;
		$this->position = max(0, $position);
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getSiteId(): int
	{
		return $this->siteId;
	}

	public function getBundleId(): int
	{
		return $this->bundleId;
	}

	public function getSlotId(): ?int
	{
		return $this->slotId;
	}

	public function getComponentVariantId(): int
	{
		return $this->componentVariantId;
	}

	public function getQuantity(): int
	{
		return $this->quantity;
	}

	public function setQuantity(int $quantity): self
	{
		$this->quantity = max(1, $quantity);

		return $this;
	}

	public function isDefaultSelected(): bool
	{
		return $this->defaultSelected;
	}

	public function setDefaultSelected(bool $defaultSelected): self
	{
		$this->defaultSelected = $defaultSelected;

		return $this;
	}

	public function getPriceOverrideMinor(): ?int
	{
		return $this->priceOverrideMinor;
	}

	public function setPriceOverrideMinor(?int $priceOverrideMinor): self
	{
		$this->priceOverrideMinor = null !== $priceOverrideMinor ? max(0, $priceOverrideMinor) : null;

		return $this;
	}

	public function getPosition(): int
	{
		return $this->position;
	}

	public function setPosition(int $position): self
	{
		$this->position = max(0, $position);

		return $this;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function toArray(): array
	{
		return [
			'id' => $this->id,
			'siteId' => $this->siteId,
			'bundleId' => $this->bundleId,
			'slotId' => $this->slotId,
			'componentVariantId' => $this->componentVariantId,
			'quantity' => $this->quantity,
			'defaultSelected' => $this->defaultSelected,
			'priceOverrideMinor' => $this->priceOverrideMinor,
			'position' => $this->position,
		];
	}
}
