<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceShipping\Calculator;

use iikiti\Extension\EcommerceCore\Money\Money;
use iikiti\Extension\EcommerceShipping\Contract\ShippingRateCalculatorInterface;

final readonly class FlatRateCalculator implements ShippingRateCalculatorInterface
{
	#[\Override]
	public function getType(): string
	{
		return 'flat_rate';
	}

	#[\Override]
	public function calculate(int $totalWeightGrams, int $itemCount, string $currencyCode, array $configuration): Money
	{
		$amountMinor = is_int($configuration['amount_minor'] ?? null) ? max(0, $configuration['amount_minor']) : 0;
		$perItem = (bool) ($configuration['per_item'] ?? false);

		return Money::ofMinor($perItem ? $amountMinor * max(0, $itemCount) : $amountMinor, $currencyCode);
	}
}
