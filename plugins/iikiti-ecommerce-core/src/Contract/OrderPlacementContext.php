<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCore\Contract;

/**
 * Immutable context passed to ContextAwareCartDiscountEvaluatorInterface and
 * ContextAwareOrderPlacementHookInterface during checkout / order conversion.
 */
final readonly class OrderPlacementContext
{
	/**
	 * @param list<int>                                                                                                                                      $productIds
	 * @param list<int>                                                                                                                                      $taxonomyTermIds
	 * @param list<array{orderItemId: int, productId: int, variantId: int, sku: string, title: string, quantity: int, unitPriceMinor: int, totalMinor: int}> $orderLineSnapshots
	 * @param array<string, mixed>                                                                                                                           $metadata
	 */
	public function __construct(
		public int $siteId,
		public int $orderId,
		public string $orderNumber,
		public ?int $cartId,
		public ?int $userId,
		public bool $isAuthenticated,
		public string $customerEmail,
		public ?string $customerPhone,
		public CustomerPricingContext $pricingContext,
		public ?string $appliedCouponCode,
		public string $currencyCode,
		public int $subtotalMinor,
		public int $totalItemQuantity,
		public array $productIds = [],
		public array $taxonomyTermIds = [],
		public ?bool $isFirstOrder = null,
		public bool $priceListOrAccountDiscountApplied = false,
		public array $orderLineSnapshots = [],
		public array $metadata = [],
	) {
	}
}
