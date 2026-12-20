<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceShippingCarriers\Contract;

final readonly class CarrierParcel
{
	public function __construct(
		public int $weightGrams,
		public int $lengthMm = 200,
		public int $widthMm = 150,
		public int $heightMm = 100,
	) {
	}
}
