<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceAbandonedCart\Message;

final readonly class SendAbandonedCartReminderMessage
{
	public function __construct(
		public int $siteId,
		public int $recoveryId,
		public int $stepNumber,
	) {
	}
}
