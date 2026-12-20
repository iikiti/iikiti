<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceTaxProviders\Message;

final readonly class VoidTaxTransactionMessage
{
	public function __construct(
		public int $siteId,
		public int $orderId,
		public ?int $refundAmountMinor = null,
		public string $reason = 'cancelled',
	) {
	}
}
