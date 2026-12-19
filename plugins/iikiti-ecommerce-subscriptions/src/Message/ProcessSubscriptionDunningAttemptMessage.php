<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceSubscriptions\Message;

final readonly class ProcessSubscriptionDunningAttemptMessage
{
	public function __construct(
		public int $siteId,
		public int $subscriptionId,
		public string $source = 'scheduler',
	) {
	}
}
