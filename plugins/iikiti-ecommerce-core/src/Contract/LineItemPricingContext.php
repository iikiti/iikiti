<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCore\Contract;

use iikiti\Extension\EcommerceCore\Money\Money;

/**
 * Authoritative line-item pricing input passed to ContextAwarePriceResolverInterface
 * so percentage-off, product/taxonomy scopes, min_subtotal tiers, and AccountType
 * discounts can execute consistently across catalog, cart, and checkout.
 */
final readonly class LineItemPricingContext
{
	/**
	 * @param list<int> $taxonomyTermIds
	 */
	public function __construct(
		public int $siteId,
		public int $variantId,
		public int $quantity,
		public string $currencyCode,
		public Money $baseUnitPrice,
		public CustomerPricingContext $customerContext,
		public ?int $productId = null,
		public array $taxonomyTermIds = [],
		public ?int $lineSubtotalMinor = null,
	) {
	}
}
