<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommercePromotions\Contract;

use iikiti\Extension\EcommerceCore\Contract\PriceableCartInterface;
use iikiti\Extension\EcommerceCore\Money\Money;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

#[AutoconfigureTag('iikiti.ecommerce.promotion_action')]
interface PromotionActionApplicatorInterface
{
	public function getType(): string;

	/**
	 * Returns the discount amount (positive Money representing reduction) to apply.
	 *
	 * @param array<string, mixed> $configuration
	 */
	public function calculateDiscount(PriceableCartInterface $cart, array $configuration): Money;
}
