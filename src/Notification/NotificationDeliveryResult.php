<?php

declare(strict_types=1);

namespace iikiti\CMS\Notification;

final readonly class NotificationDeliveryResult
{
	public function __construct(
		public bool $sent,
		public string $channel,
		public ?string $reason = null,
		public ?int $notificationId = null,
	) {
	}
}
