<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCore\Event;

final readonly class OrderPlacedEvent
{
	public function __construct(
		public int $siteId,
		public int $orderId,
		public string $orderNumber,
		public int $totalMinor,
		public string $currencyCode,
		public ?int $userId = null,
		public ?int $cartId = null,
		public string $orderState = '',
	) {
	}
}
