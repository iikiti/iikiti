<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommercePayments\Event;

/**
 * Dispatched when a verified, deduplicated payment webhook event is processed asynchronously.
 */
final readonly class PaymentWebhookReceivedEvent
{
	/**
	 * @param array<string, scalar|null> $summary Redacted allowlisted webhook metadata
	 */
	public function __construct(
		public int $siteId,
		public string $gatewayCode,
		public string $externalEventId,
		public string $eventType,
		public array $summary = [],
	) {
	}
}
