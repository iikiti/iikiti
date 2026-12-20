<?php

declare(strict_types=1);

namespace iikiti\CMS\Notification\Message;

final readonly class ProcessNotificationDigestsMessage
{
	public function __construct(
		public int $limit = 200,
	) {
	}
}
