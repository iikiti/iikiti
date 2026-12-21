<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCore\Contract;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Contributes AccountType (B2C/B2B) or Company pricing context for an authenticated user
 * on a site. Higher priority providers win (e.g., B2B company overrides direct assignment,
 * which overrides UserGroup-linked AccountType fallback).
 */
#[AutoconfigureTag('iikiti.ecommerce.customer_pricing_context_provider')]
interface CustomerPricingContextProviderInterface
{
	public function getPriority(): int;

	/**
	 * @param list<int> $baseUserGroupIds site-scoped user_group_memberships excluding `account_type:%` provenance rows
	 */
	public function resolveContext(int $siteId, int $userId, array $baseUserGroupIds): ?CustomerPricingContext;
}
