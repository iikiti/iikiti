<?php

declare(strict_types=1);

namespace iikiti\Extension\Events\Message;

final readonly class SendEventEmailMessage
{
	public function __construct(
		public int $siteId,
		public int $bookingId,
		public string $senderKey,
		public string $reason = '',
		public bool $includeIcs = true,
		public bool $cancelIcs = false,
		public string $dedupeSuffix = '',
	) {
	}
}
