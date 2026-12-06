<?php

declare(strict_types=1);

namespace iikiti\Extension\Comments\Message;

final readonly class SendCommentNotification
{
	public function __construct(
		public int $deliveryId,
		public int $siteId,
		public string $recipient,
		public string $subject,
		public string $bodyText,
	) {
	}
}
