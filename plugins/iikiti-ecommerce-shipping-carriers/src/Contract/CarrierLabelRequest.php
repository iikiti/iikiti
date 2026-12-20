<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceShippingCarriers\Contract;

final readonly class CarrierLabelRequest
{
	public function __construct(
		public int $siteId,
		public int $shipmentId,
		public int $orderId,
		public CarrierAddress $origin,
		public CarrierAddress $destination,
		public CarrierParcel $parcel,
		public string $serviceCode,
		public string $labelFormat = 'pdf',
		public ?string $rateId = null,
		public ?string $externalShipmentId = null,
		public string $currencyCode = 'USD',
		public ?string $carrierCode = null,
	) {
	}
}
