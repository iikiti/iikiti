<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCore\Event;

final readonly class RecurringBillingEvent
{
	/**
	 * @param array<string, mixed> $payload
	 */
	public function __construct(
		public int $siteId,
		public string $gatewayCode,
		public string $eventType,
		public string $externalSubscriptionId,
		public array $payload = [],
	) {
	}
}
