<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommercePromotions\Action;

use iikiti\Extension\EcommerceCore\Contract\PriceableCartInterface;
use iikiti\Extension\EcommerceCore\Money\Money;
use iikiti\Extension\EcommercePromotions\Contract\PromotionActionApplicatorInterface;

final readonly class OrderPercentageDiscountAction implements PromotionActionApplicatorInterface
{
	#[\Override]
	public function getType(): string
	{
		return 'order_percentage_discount';
	}

	#[\Override]
	public function calculateDiscount(PriceableCartInterface $cart, array $configuration): Money
	{
		$percent = $configuration['percentage'] ?? '0';
		if (!is_numeric($percent)) {
			return Money::zero($cart->getCurrencyCode());
		}
		$rateFloat = (float) $percent / 100.0;
		if ($rateFloat <= 0.0 || $rateFloat > 1.0) {
			return Money::zero($cart->getCurrencyCode());
		}

		$rate = rtrim(rtrim(number_format($rateFloat, 8, '.', ''), '0'), '.');

		return $cart->getSubtotal()->multiply('' === $rate ? '0' : $rate);
	}
}
