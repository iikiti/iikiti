<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceBopis\Event;

final readonly class PickupReadyEvent
{
	public function __construct(
		public int $siteId,
		public int $pickupOrderId,
		public int $orderId,
		public string $orderNumber,
		public int $businessLocationId,
		public string $expiresAt,
	) {
	}
}
