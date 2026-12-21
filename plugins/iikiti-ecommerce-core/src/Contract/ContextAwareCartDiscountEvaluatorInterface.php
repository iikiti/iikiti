<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCore\Contract;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Context-aware variant of CartDiscountEvaluatorInterface carrying full
 * CustomerPricingContext, identity, taxonomy terms, and price-list stacking flag.
 */
#[AutoconfigureTag('iikiti.ecommerce.context_aware_cart_discount_evaluator')]
interface ContextAwareCartDiscountEvaluatorInterface
{
	public function getPriority(): int;

	/**
	 * @return list<CartDiscountLine>
	 */
	public function evaluateContextualDiscounts(PriceableCartInterface $cart, OrderPlacementContext $context): array;
}
