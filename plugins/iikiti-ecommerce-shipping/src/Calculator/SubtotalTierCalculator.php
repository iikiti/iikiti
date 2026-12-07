<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceShipping\Calculator;

use iikiti\Extension\EcommerceCore\Money\Money;
use iikiti\Extension\EcommerceShipping\Contract\ShippingRateCalculatorInterface;

final class SubtotalTierCalculator implements ShippingRateCalculatorInterface
{
	#[\Override]
	public function getType(): string
	{
		return 'subtotal_tier';
	}

	/**
	 * @param array<string, mixed> $configuration
	 */
	#[\Override]
	public function calculate(int $totalWeightGrams, int $itemCount, string $currencyCode, array $configuration): Money
	{
		$cartSubtotalMinor = isset($configuration['cart_subtotal_minor']) && is_int($configuration['cart_subtotal_minor']) ?
			$configuration['cart_subtotal_minor'] :
			0;

		$tiers = $configuration['tiers'] ?? [];
		if (!is_array($tiers)) {
			return Money::zero($currencyCode);
		}

		$matchedAmount = null;
		$bestMin = -1;
		foreach ($tiers as $tier) {
			if (!is_array($tier)) {
				continue;
			}
			$min = isset($tier['min_subtotal_minor']) && is_int($tier['min_subtotal_minor']) ? $tier['min_subtotal_minor'] : 0;
			$max = isset($tier['max_subtotal_minor']) && is_int($tier['max_subtotal_minor']) ? $tier['max_subtotal_minor'] : null;
			$amount = isset($tier['amount_minor']) && is_int($tier['amount_minor']) ? max(0, $tier['amount_minor']) : 0;

			if ($cartSubtotalMinor >= $min && (null === $max || $cartSubtotalMinor <= $max) && $min >= $bestMin) {
				$bestMin = $min;
				$matchedAmount = $amount;
			}
		}

		return Money::ofMinor($matchedAmount ?? 0, $currencyCode);
	}
}
