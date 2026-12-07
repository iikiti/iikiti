<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceSubscriptions\Service;

use iikiti\Extension\EcommerceSubscriptions\Entity\Subscription;

final class SubscriptionDunningService
{
	private const MAX_ATTEMPTS = 3;

	public function shouldExpire(Subscription $subscription): bool
	{
		return $subscription->getDunningAttemptCount() >= self::MAX_ATTEMPTS;
	}
}
