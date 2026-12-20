<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceTaxProviders\Contract;

final readonly class LiveTaxCommitRequest
{
	/**
	 * @param list<LiveTaxLineItem> $lineItems
	 * @param array<string, mixed>  $destination
	 * @param array<string, mixed>  $originAddress
	 * @param array<string, mixed>  $providerOptions
	 */
	public function __construct(
		public int $siteId,
		public int $orderId,
		public string $orderNumber,
		public string $currencyCode,
		public int $totalTaxMinor,
		public ?string $calculationRef = null,
		public array $providerOptions = [],
		public array $lineItems = [],
		public int $subtotalMinor = 0,
		public int $shippingMinor = 0,
		public int $discountMinor = 0,
		public array $destination = [],
		public array $originAddress = [],
	) {
	}
}
