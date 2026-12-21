<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCore\Contract;

use iikiti\Extension\EcommerceCore\Money\Money;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Extended price resolver receiving base unit price, product/taxonomy scope,
 * line subtotal, and CustomerPricingContext. Coexists alongside PriceResolverInterface
 * so existing resolvers remain untouched.
 */
#[AutoconfigureTag('iikiti.ecommerce.context_aware_price_resolver')]
interface ContextAwarePriceResolverInterface
{
	public function getPriority(): int;

	public function resolveContextualUnitPrice(LineItemPricingContext $context): ?Money;
}
