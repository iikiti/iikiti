<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommercePayments\Message;

final readonly class ProcessPaymentWebhookMessage
{
	public function __construct(
		public int $siteId,
		public string $gatewayCode,
		public string $externalEventId,
	) {
	}
}
