<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceTaxProviders\Contract;

use iikiti\Extension\EcommerceCore\Money\Money;

final readonly class LiveTaxQuote
{
	/**
	 * @param list<array{label: string, rate: string, amount: Money}> $lines
	 */
	public function __construct(
		public Money $totalTax,
		public array $lines,
		public ?string $calculationRef = null,
		public bool $reverseCharge = false,
	) {
	}
}
