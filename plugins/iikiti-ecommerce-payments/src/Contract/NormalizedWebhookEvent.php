<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommercePayments\Contract;

final readonly class NormalizedWebhookEvent
{
	/**
	 * @param array<string, mixed> $payload
	 */
	public function __construct(
		public string $externalEventId,
		public string $eventType,
		public array $payload = [],
	) {
	}
}
