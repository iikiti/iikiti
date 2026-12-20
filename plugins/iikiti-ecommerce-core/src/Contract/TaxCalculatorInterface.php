<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCore\Contract;

use iikiti\Extension\EcommerceCore\Money\Money;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

#[AutoconfigureTag('iikiti.ecommerce.tax_calculator')]
interface TaxCalculatorInterface
{
	public function getPriority(): int;

	/**
	 * @param array{country: string, state?: string|null, postalCode?: string|null, city?: string|null, line1?: string|null, vatId?: string|null, discountMinor?: int} $destination
	 */
	public function supports(int $siteId, array $destination): bool;

	/**
	 * @param array{country: string, state?: string|null, postalCode?: string|null, city?: string|null, line1?: string|null, vatId?: string|null, discountMinor?: int} $destination
	 *
	 * @return array{totalTax: Money, lines: list<array{label: string, rate: string, amount: Money}>, reverseCharge?: bool, calculationRef?: string|null, providerCode?: string|null}
	 */
	public function calculate(PriceableCartInterface $cart, array $destination, bool $taxInclusive): array;
}
