<?php

declare(strict_types=1);

namespace iikiti\CMS\Notification\Message;

/**
 * Signed async Messenger message delivering an instant notification over an
 * external channel (`email`, `web_push`) after DB commit.
 */
final readonly class DispatchNotificationChannelMessage
{
	public function __construct(
		public int $notificationId,
		public int $recipientUserId,
		public string $channel,
	) {
	}
}
