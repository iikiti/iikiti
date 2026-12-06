<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceShipping\Contract;

use iikiti\Extension\EcommerceCore\Money\Money;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

#[AutoconfigureTag('iikiti.ecommerce.shipping_calculator')]
interface ShippingRateCalculatorInterface
{
	public function getType(): string;

	/**
	 * @param array<string, mixed> $configuration
	 */
	public function calculate(int $totalWeightGrams, int $itemCount, string $currencyCode, array $configuration): Money;
}
