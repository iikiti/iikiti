<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceShippingCarriers\Contract;

final readonly class NormalizedTrackingBatch
{
	/**
	 * @param list<NormalizedTrackingEvent> $events
	 */
	public function __construct(
		public array $events,
		public int $ackStatus = 200,
		public ?string $ackBody = null,
	) {
	}
}
