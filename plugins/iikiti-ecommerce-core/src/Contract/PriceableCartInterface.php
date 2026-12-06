<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCore\Contract;

use iikiti\Extension\EcommerceCore\Money\Money;

/**
 * Acyclic cart contract consumed by promotions, shipping, and tax calculators
 * without creating a dependency on iikiti-ecommerce-checkout.
 */
interface PriceableCartInterface
{
	public function getSiteId(): int;

	public function getCurrencyCode(): string;

	public function getUserId(): ?int;

	/** @return list<int> */
	public function getCustomerGroupIds(): array;

	/** @return list<PriceableLineItemInterface> */
	public function getPriceableItems(): array;

	public function getSubtotal(): Money;

	public function getShippingTotal(): Money;

	public function getAppliedCouponCode(): ?string;
}
