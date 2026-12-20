<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceTaxProviders\Contract;

final readonly class LiveTaxRequest
{
	/**
	 * @param list<LiveTaxLineItem>                                                                                                               $lineItems
	 * @param array{country: string, state?: string|null, postalCode?: string|null, city?: string|null, line1?: string|null, vatId?: string|null} $destination
	 * @param array<string, mixed>                                                                                                                $originAddress
	 * @param array<string, mixed>                                                                                                                $providerOptions
	 */
	public function __construct(
		public int $siteId,
		public string $currencyCode,
		public array $lineItems,
		public int $shippingMinor,
		public int $discountMinor,
		public bool $taxInclusive,
		public array $destination,
		public array $originAddress = [],
		public array $providerOptions = [],
		public ?string $customerReference = null,
	) {
	}
}
