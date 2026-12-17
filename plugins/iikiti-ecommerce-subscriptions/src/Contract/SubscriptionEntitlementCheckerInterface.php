<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceSubscriptions\Contract;

/**
 * Checks whether a user holds an active/trialing subscription entitlement on a site.
 */
interface SubscriptionEntitlementCheckerInterface
{
	/**
	 * @param list<int> $requiredPlanIds Empty array means any active/trialing subscription on the site
	 */
	public function hasActiveSubscription(int $siteId, int $userId, array $requiredPlanIds = []): bool;
}
