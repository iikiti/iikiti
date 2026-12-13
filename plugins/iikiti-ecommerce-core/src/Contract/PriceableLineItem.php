<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCore\Contract;

use iikiti\Extension\EcommerceCore\Money\Money;

final readonly class PriceableLineItem implements PriceableLineItemInterface
{
	/**
	 * @param list<int> $taxonTermIds
	 */
	public function __construct(
		private int $productId,
		private int $variantId,
		private string $sku,
		private int $quantity,
		private Money $unitPrice,
		private Money $lineTotal,
		private string $taxClassCode = 'standard',
		private array $taxonTermIds = [],
	) {
	}

	#[\Override]
	public function getProductId(): int
	{
		return $this->productId;
	}

	#[\Override]
	public function getVariantId(): int
	{
		return $this->variantId;
	}

	#[\Override]
	public function getSku(): string
	{
		return $this->sku;
	}

	#[\Override]
	public function getQuantity(): int
	{
		return $this->quantity;
	}

	#[\Override]
	public function getUnitPrice(): Money
	{
		return $this->unitPrice;
	}

	#[\Override]
	public function getLineTotal(): Money
	{
		return $this->lineTotal;
	}

	#[\Override]
	public function getTaxClassCode(): string
	{
		return $this->taxClassCode;
	}

	#[\Override]
	public function getTaxonTermIds(): array
	{
		return $this->taxonTermIds;
	}
}
