<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceTaxProviders\Message;

final readonly class CommitTaxTransactionMessage
{
	public function __construct(
		public int $siteId,
		public int $orderId,
	) {
	}
}
