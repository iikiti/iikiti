<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceTaxProviders\Contract;

final readonly class LiveTaxVoidRequest
{
	/**
	 * @param array<string, mixed> $providerOptions
	 */
	public function __construct(
		public int $siteId,
		public int $orderId,
		public string $orderNumber,
		public string $externalTransactionId,
		public string $currencyCode,
		public ?int $refundAmountMinor = null,
		public string $reason = 'cancelled',
		public array $providerOptions = [],
	) {
	}
}
