<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceShippingCarriers\Contract;

use iikiti\Extension\EcommerceCore\Money\Money;

final readonly class CarrierRateQuote
{
	public function __construct(
		public string $serviceCode,
		public string $label,
		public Money $amount,
		public ?string $rateId = null,
		public ?int $estimatedDays = null,
	) {
	}
}
