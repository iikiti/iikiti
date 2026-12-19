<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCore\Contract;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Computes server-verified cart-level discounts (e.g. mix-and-match bundle savings
 * or validated upsell offer tokens) inside StorefrontCheckoutController::placeOrder().
 */
#[AutoconfigureTag('iikiti.ecommerce.cart_discount_evaluator')]
interface CartDiscountEvaluatorInterface
{
	public function getPriority(): int;

	/**
	 * @return list<CartDiscountLine>
	 */
	public function evaluateCartDiscounts(int $siteId, int $cartId, PriceableCartInterface $cart): array;
}
