<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceShippingCarriers\Contract;

use iikiti\Extension\EcommerceCore\Money\Money;

final readonly class CarrierLabelResult
{
	public function __construct(
		public bool $success,
		public ?string $externalShipmentId = null,
		public ?string $externalRateId = null,
		public ?string $trackingNumber = null,
		public ?string $trackingUrl = null,
		public string $labelFormat = 'pdf',
		public ?string $labelBytes = null,
		public ?string $labelUrl = null,
		public ?Money $cost = null,
		public ?string $errorMessage = null,
	) {
	}
}
