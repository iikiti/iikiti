<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceShipping\Calculator;

use iikiti\Extension\EcommerceCore\Money\Money;
use iikiti\Extension\EcommerceShipping\Contract\ShippingRateCalculatorInterface;

final class FreeShippingCalculator implements ShippingRateCalculatorInterface
{
	#[\Override]
	public function getType(): string
	{
		return 'free';
	}

	/**
	 * @param array<string, mixed> $configuration
	 */
	#[\Override]
	public function calculate(int $totalWeightGrams, int $itemCount, string $currencyCode, array $configuration): Money
	{
		$minSubtotalMinor = isset($configuration['min_subtotal_minor']) && is_int($configuration['min_subtotal_minor']) ?
			$configuration['min_subtotal_minor'] :
			null;
		$cartSubtotalMinor = isset($configuration['cart_subtotal_minor']) && is_int($configuration['cart_subtotal_minor']) ?
			$configuration['cart_subtotal_minor'] :
			null;

		if (null !== $minSubtotalMinor && (null === $cartSubtotalMinor || $cartSubtotalMinor < $minSubtotalMinor)) {
			$fallbackAmount = isset($configuration['fallback_amount_minor']) && is_int($configuration['fallback_amount_minor']) ?
				max(0, $configuration['fallback_amount_minor']) :
				0;

			return Money::ofMinor($fallbackAmount, $currencyCode);
		}

		return Money::zero($currencyCode);
	}
}
