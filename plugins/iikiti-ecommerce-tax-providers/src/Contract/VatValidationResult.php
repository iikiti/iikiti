<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceTaxProviders\Contract;

final readonly class VatValidationResult
{
	public function __construct(
		public bool $valid,
		public bool $reverseChargeEligible,
		public string $countryCode,
		public string $vatNumber,
		public string $source,
		public ?string $traderName = null,
		public ?string $traderAddress = null,
		public ?string $requestIdentifier = null,
		public bool $cached = false,
		public bool $serviceUnavailable = false,
		public ?string $error = null,
	) {
	}

	/** @return array<string, scalar|null> */
	public function toArray(): array
	{
		return [
			'valid' => $this->valid,
			'reverseChargeEligible' => $this->reverseChargeEligible,
			'countryCode' => $this->countryCode,
			'vatNumber' => $this->vatNumber,
			'source' => $this->source,
			'traderName' => $this->traderName,
			'cached' => $this->cached,
			'serviceUnavailable' => $this->serviceUnavailable,
			'error' => $this->error,
		];
	}
}
