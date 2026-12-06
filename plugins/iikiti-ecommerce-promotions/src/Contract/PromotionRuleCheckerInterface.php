<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommercePromotions\Contract;

use iikiti\Extension\EcommerceCore\Contract\PriceableCartInterface;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

#[AutoconfigureTag('iikiti.ecommerce.promotion_rule')]
interface PromotionRuleCheckerInterface
{
	public function getType(): string;

	/**
	 * @param array<string, mixed> $configuration
	 */
	public function isEligible(PriceableCartInterface $cart, array $configuration): bool;
}
