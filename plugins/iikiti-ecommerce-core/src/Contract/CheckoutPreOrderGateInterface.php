<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCore\Contract;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Optional gate executed during checkout BEFORE Order creation and inventory reservation.
 * Used by iikiti-ecommerce-b2b to hold over-threshold purchases in pending approval
 * and to fail closed on Net-Terms credit limit violations.
 */
#[AutoconfigureTag('iikiti.ecommerce.checkout_pre_order_gate')]
interface CheckoutPreOrderGateInterface
{
	public function getPriority(): int;

	/**
	 * @param array<string, mixed> $requestPayload
	 */
	public function evaluate(OrderPlacementContext $context, array $requestPayload): CheckoutGateResult;
}
