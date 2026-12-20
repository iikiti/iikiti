<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCore\Contract;

use iikiti\Extension\EcommerceCore\Money\Money;

/**
 * Authoritative quote and tax destination returned by an OrderFulfillmentProcessorInterface.
 *
 * `taxDestination['country']` is required to satisfy TaxCalculatorInterface.
 */
final readonly class FulfillmentQuoteResult
{
	/**
	 * @param array{country: string, state?: string|null, postalCode?: string|null, city?: string|null, line1?: string|null, vatId?: string|null} $taxDestination
	 * @param array<string, mixed>                                                                                                                $metadata
	 */
	public function __construct(
		public Money $fulfillmentFee,
		public array $taxDestination,
		public string $label,
		public array $metadata = [],
	) {
	}
}
