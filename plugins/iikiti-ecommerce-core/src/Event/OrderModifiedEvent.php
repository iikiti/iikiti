<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCore\Event;

final readonly class OrderModifiedEvent
{
	/**
	 * @param array<string, mixed> $changes
	 */
	public function __construct(
		public int $siteId,
		public int $orderId,
		public string $orderNumber,
		public string $modificationType,
		public array $changes = [],
	) {
	}
}
