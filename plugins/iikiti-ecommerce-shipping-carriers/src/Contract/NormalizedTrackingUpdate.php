<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceShippingCarriers\Contract;

final readonly class NormalizedTrackingUpdate
{
	/**
	 * @param list<NormalizedTrackingEvent> $events
	 */
	public function __construct(
		public string $trackingNumber,
		public string $status,
		public array $events = [],
	) {
	}
}
