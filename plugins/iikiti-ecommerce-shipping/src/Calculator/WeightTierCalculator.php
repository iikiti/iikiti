<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceShipping\Calculator;

use iikiti\Extension\EcommerceCore\Money\Money;
use iikiti\Extension\EcommerceShipping\Contract\ShippingRateCalculatorInterface;

final readonly class WeightTierCalculator implements ShippingRateCalculatorInterface
{
	#[\Override]
	public function getType(): string
	{
		return 'weight_tier';
	}

	#[\Override]
	public function calculate(int $totalWeightGrams, int $itemCount, string $currencyCode, array $configuration): Money
	{
		$tiers = is_array($configuration['tiers'] ?? null) ? $configuration['tiers'] : [];
		$fallbackMinor = is_int($configuration['fallback_amount_minor'] ?? null) ? max(0, $configuration['fallback_amount_minor']) : 0;

		foreach ($tiers as $tier) {
			if (!is_array($tier)) {
				continue;
			}
			$maxGrams = is_int($tier['max_grams'] ?? null) ? $tier['max_grams'] : null;
			$amountMinor = is_int($tier['amount_minor'] ?? null) ? max(0, $tier['amount_minor']) : 0;
			if (null === $maxGrams || $totalWeightGrams <= $maxGrams) {
				return Money::ofMinor($amountMinor, $currencyCode);
			}
		}

		return Money::ofMinor($fallbackMinor, $currencyCode);
	}
}
