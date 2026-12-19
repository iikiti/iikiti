<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCore\Contract;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Extension hook invoked during StorefrontCheckoutController::placeOrder().
 * inOrderTransaction() executes inside the enclosing DB transaction after
 * ecommerce_order_items are inserted (with orderItemId & productId) and before
 * cart items are removed; throwing \DomainException rolls back the order atomically.
 */
#[AutoconfigureTag('iikiti.ecommerce.order_placement_hook')]
interface OrderPlacementHookInterface
{
	public function getPriority(): int;

	/**
	 * @param list<array{orderItemId: int, productId: int, variantId: int, sku: string, title: string, quantity: int, unitPriceMinor: int, totalMinor: int}> $orderLineSnapshots
	 */
	public function inOrderTransaction(int $siteId, int $orderId, int $cartId, array $orderLineSnapshots): void;

	public function postCommitOrderPlaced(int $siteId, int $orderId, int $cartId): void;
}
