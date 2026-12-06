<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCore\Contract;

use iikiti\Extension\EcommerceCore\Money\Money;

interface PriceableLineItemInterface
{
	public function getProductId(): int;

	public function getVariantId(): int;

	public function getSku(): string;

	public function getQuantity(): int;

	public function getUnitPrice(): Money;

	public function getLineTotal(): Money;

	public function getTaxClassCode(): string;

	/** @return list<int> */
	public function getTaxonTermIds(): array;
}
