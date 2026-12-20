<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceShippingCarriers\Contract;

final readonly class CarrierAddress
{
	public function __construct(
		public string $country,
		public ?string $name = null,
		public ?string $company = null,
		public ?string $line1 = null,
		public ?string $line2 = null,
		public ?string $city = null,
		public ?string $state = null,
		public ?string $postalCode = null,
		public ?string $phone = null,
		public ?string $email = null,
	) {
	}
}
