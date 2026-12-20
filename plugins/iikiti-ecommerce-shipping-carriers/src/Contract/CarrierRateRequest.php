<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceShippingCarriers\Contract;

final readonly class CarrierRateRequest
{
	public function __construct(
		public int $siteId,
		public CarrierAddress $origin,
		public CarrierAddress $destination,
		public CarrierParcel $parcel,
		public string $currencyCode = 'USD',
		public int $itemCount = 1,
	) {
	}
}
