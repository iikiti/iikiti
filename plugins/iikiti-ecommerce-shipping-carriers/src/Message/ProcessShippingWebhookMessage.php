<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceShippingCarriers\Message;

final readonly class ProcessShippingWebhookMessage
{
	public function __construct(
		public int $siteId,
		public string $carrierCode,
		public string $externalEventId,
	) {
	}
}
