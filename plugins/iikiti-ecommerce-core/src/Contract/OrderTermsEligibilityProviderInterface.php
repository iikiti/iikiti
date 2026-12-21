<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCore\Contract;

/**
 * Implemented by iikiti-ecommerce-b2b and optionally injected into
 * iikiti-ecommerce-checkout workflow guards for Net-Terms order transitions.
 * Callers MUST fail closed when no provider is registered.
 */
interface OrderTermsEligibilityProviderInterface
{
	public function hasActiveNetTerms(int $siteId, int $orderId): bool;

	public function canCancelUnpaidTermsOrder(int $siteId, int $orderId): bool;
}
