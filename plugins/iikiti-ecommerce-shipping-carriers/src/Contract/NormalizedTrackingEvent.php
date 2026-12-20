<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceShippingCarriers\Contract;

final readonly class NormalizedTrackingEvent
{
	public function __construct(
		public string $externalEventId,
		public string $trackingNumber,
		public string $status,
		public \DateTimeImmutable $occurredAt,
		public ?string $rawStatus = null,
		public ?string $message = null,
		public ?string $location = null,
	) {
	}
}
