<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceB2b\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ecommerce_b2b_rfq_items')]
#[ORM\Index(name: 'idx_ecom_b2b_rfq_items_rfq', columns: ['rfq_id'])]
class B2bRfqItem
{
	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'rfq_id', type: Types::BIGINT)]
	private int $rfqId;

	#[ORM\Column(name: 'variant_id', type: Types::BIGINT)]
	private int $variantId;

	#[ORM\Column(name: 'product_id', type: Types::BIGINT)]
	private int $productId = 0;

	#[ORM\Column(name: 'sku', type: Types::STRING, length: 96)]
	private string $sku;

	#[ORM\Column(name: 'title', type: Types::STRING, length: 255)]
	private string $title;

	#[ORM\Column(name: 'quantity', type: Types::INTEGER)]
	private int $quantity;

	#[ORM\Column(name: 'list_unit_price_minor', type: Types::BIGINT)]
	private int $listUnitPriceMinor = 0;

	#[ORM\Column(name: 'requested_unit_price_minor', type: Types::BIGINT, nullable: true)]
	private ?int $requestedUnitPriceMinor = null;

	#[ORM\Column(name: 'quoted_unit_price_minor', type: Types::BIGINT, nullable: true)]
	private ?int $quotedUnitPriceMinor = null;

	#[ORM\Column(name: 'notes', type: Types::TEXT, nullable: true)]
	private ?string $notes = null;

	public function __construct(
		int $rfqId,
		int $variantId,
		int $productId,
		string $sku,
		string $title,
		int $quantity,
		int $listUnitPriceMinor,
		?int $requestedUnitPriceMinor = null,
	) {
		if ($quantity < 1) {
			throw new \InvalidArgumentException('RFQ item quantity must be >= 1.');
		}
		$this->rfqId = $rfqId;
		$this->variantId = $variantId;
		$this->productId = $productId;
		$this->sku = $sku;
		$this->title = substr($title, 0, 255);
		$this->quantity = $quantity;
		$this->listUnitPriceMinor = max(0, $listUnitPriceMinor);
		$this->requestedUnitPriceMinor = null !== $requestedUnitPriceMinor ? max(0, $requestedUnitPriceMinor) : null;
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getRfqId(): int
	{
		return $this->rfqId;
	}

	public function getVariantId(): int
	{
		return $this->variantId;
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

	public function getQuantity(): int
	{
		return $this->quantity;
	}

	public function setQuantity(int $quantity): self
	{
		$this->quantity = max(1, $quantity);

		return $this;
	}

	public function getListUnitPriceMinor(): int
	{
		return $this->listUnitPriceMinor;
	}

	public function getRequestedUnitPriceMinor(): ?int
	{
		return $this->requestedUnitPriceMinor;
	}

	public function getQuotedUnitPriceMinor(): ?int
	{
		return $this->quotedUnitPriceMinor;
	}

	public function setQuotedUnitPriceMinor(?int $minor): self
	{
		$this->quotedUnitPriceMinor = null !== $minor ? max(0, $minor) : null;

		return $this;
	}

	public function getEffectiveUnitPriceMinor(): int
	{
		return $this->quotedUnitPriceMinor ?? $this->listUnitPriceMinor;
	}

	public function getNotes(): ?string
	{
		return $this->notes;
	}

	public function setNotes(?string $notes): self
	{
		$this->notes = null !== $notes && '' !== trim($notes) ? trim($notes) : null;

		return $this;
	}

	/** @return array<string, mixed> */
	public function toArray(): array
	{
		return [
			'id' => $this->id,
			'variantId' => $this->variantId,
			'productId' => $this->productId,
			'sku' => $this->sku,
			'title' => $this->title,
			'quantity' => $this->quantity,
			'listUnitPriceMinor' => $this->listUnitPriceMinor,
			'requestedUnitPriceMinor' => $this->requestedUnitPriceMinor,
			'quotedUnitPriceMinor' => $this->quotedUnitPriceMinor,
			'notes' => $this->notes,
		];
	}
}
