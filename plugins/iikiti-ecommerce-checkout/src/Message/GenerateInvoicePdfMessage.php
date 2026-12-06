<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCheckout\Message;

final readonly class GenerateInvoicePdfMessage
{
	public function __construct(
		public int $siteId,
		public int $orderId,
	) {
	}
}
