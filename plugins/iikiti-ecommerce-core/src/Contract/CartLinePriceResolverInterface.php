<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCore\Contract;

use iikiti\Extension\EcommerceCore\Money\Money;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Resolves the authoritative unit price for a specific persisted cart line item.
 * Unlike PriceResolverInterface, this contract receives cartId and cartItemId so
 * cart-specific selections (e.g. mix-and-match bundles) can be priced server-side
 * during StorefrontCheckoutController::placeOrder().
 */
#[AutoconfigureTag('iikiti.ecommerce.cart_line_price_resolver')]
interface CartLinePriceResolverInterface
{
	public function getPriority(): int;

	public function resolveCartItemUnitPrice(
		int $siteId,
		int $cartId,
		int $cartItemId,
		int $variantId,
		int $quantity,
		string $currencyCode,
	): ?Money;
}
