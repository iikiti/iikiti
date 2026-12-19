<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCore\Event;

final readonly class PaymentStateChangedEvent
{
	public function __construct(
		public int $siteId,
		public ?int $orderId,
		public int $transactionId,
		public string $fromState,
		public string $toState,
		public int $amountMinor,
		public string $currencyCode,
		public string $sourceType = 'order',
		public ?string $sourceReference = null,
	) {
	}
}
