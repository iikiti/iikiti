<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCore\Contract;

/**
 * Implemented by iikiti-ecommerce-checkout and optionally injected into
 * iikiti-ecommerce-promotions (e.g., FirstOrderRule) to preserve the acyclic DAG.
 */
interface CustomerOrderHistoryProviderInterface
{
	public function hasPlacedOrder(int $siteId, ?int $userId, ?string $customerEmailHash = null): bool;
}
