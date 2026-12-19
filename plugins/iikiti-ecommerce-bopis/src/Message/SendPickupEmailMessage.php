<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceBopis\Message;

final readonly class SendPickupEmailMessage
{
	/**
	 * @param array<string, scalar|null> $context
	 */
	public function __construct(
		public int $siteId,
		public string $senderKey,
		public string $recipientEmail,
		public array $context = [],
	) {
	}
}
