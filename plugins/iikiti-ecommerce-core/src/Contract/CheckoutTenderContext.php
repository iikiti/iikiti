<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCore\Contract;

final readonly class CheckoutTenderContext
{
	/**
	 * @param list<array<string, mixed>> $requestedTenders
	 */
	public function __construct(
		public int $siteId,
		public int $orderId,
		public string $orderNumber,
		public ?int $userId,
		public string $customerEmail,
		public string $currencyCode,
		public array $requestedTenders = [],
	) {
	}
}
