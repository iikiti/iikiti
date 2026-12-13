<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceWishlists\Message;

final readonly class DispatchBackInStockAlertsMessage
{
	public function __construct(
		public int $siteId,
		public int $variantId,
		public int $lastId = 0,
	) {
	}
}
