<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCore\Contract;

use iikiti\Extension\EcommerceCore\Money\Money;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

#[AutoconfigureTag('iikiti.ecommerce.price_resolver')]
interface PriceResolverInterface
{
	public function getPriority(): int;

	/**
	 * @param list<int> $customerGroupIds
	 */
	public function resolveUnitPrice(
		int $siteId,
		int $variantId,
		int $quantity,
		string $currencyCode,
		array $customerGroupIds = [],
	): ?Money;
}
