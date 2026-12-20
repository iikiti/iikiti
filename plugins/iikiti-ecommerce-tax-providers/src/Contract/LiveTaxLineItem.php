<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceTaxProviders\Contract;

final readonly class LiveTaxLineItem
{
	public function __construct(
		public string $reference,
		public int $quantity,
		public int $amountMinor,
		public string $taxClassCode = 'standard',
		public ?string $description = null,
	) {
	}
}
