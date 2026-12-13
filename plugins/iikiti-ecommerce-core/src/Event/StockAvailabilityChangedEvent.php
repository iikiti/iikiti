<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCore\Event;

/**
 * Dispatched post-commit whenever a variant's site-wide available stock changes.
 */
final readonly class StockAvailabilityChangedEvent
{
	public function __construct(
		public int $siteId,
		public int $variantId,
		public int $previousAvailable,
		public int $newAvailable,
		public string $reason,
	) {
	}

	public function isRestocked(): bool
	{
		return 0 === $this->previousAvailable && $this->newAvailable > 0;
	}
}
