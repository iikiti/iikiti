<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceSubscriptions\Event;

final readonly class SubscriptionLifecycleEvent
{
	public const string EVENT_STARTED = 'started';
	public const string EVENT_RENEWED = 'renewed';
	public const string EVENT_RENEWAL_FAILED = 'renewal_failed';
	public const string EVENT_CANCELLED = 'cancelled';

	/**
	 * @param array<string, mixed> $context
	 */
	public function __construct(
		public int $siteId,
		public int $subscriptionId,
		public string $eventType,
		public string $customerEmail,
		public array $context = [],
	) {
	}
}
