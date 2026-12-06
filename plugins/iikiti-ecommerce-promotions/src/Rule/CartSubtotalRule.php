<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommercePromotions\Rule;

use iikiti\Extension\EcommerceCore\Contract\PriceableCartInterface;
use iikiti\Extension\EcommercePromotions\Contract\PromotionRuleCheckerInterface;

final readonly class CartSubtotalRule implements PromotionRuleCheckerInterface
{
	#[\Override]
	public function getType(): string
	{
		return 'cart_subtotal';
	}

	#[\Override]
	public function isEligible(PriceableCartInterface $cart, array $configuration): bool
	{
		if (isset($configuration['currency']) && is_string($configuration['currency'])) {
			if (strtoupper(trim($configuration['currency'])) !== $cart->getCurrencyCode()) {
				return false;
			}
		}

		$minMinor = is_int($configuration['min_amount_minor'] ?? null) ? $configuration['min_amount_minor'] : 0;

		return $cart->getSubtotal()->amountMinor >= $minMinor;
	}
}
