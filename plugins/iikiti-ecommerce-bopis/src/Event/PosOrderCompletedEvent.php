<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceBopis\Event;

final readonly class PosOrderCompletedEvent
{
	public function __construct(
		public int $siteId,
		public int $orderId,
		public string $orderNumber,
		public int $businessLocationId,
		public int $posSessionId,
		public string $tenderType,
		public int $amountMinor,
		public string $currencyCode,
	) {
	}
}
