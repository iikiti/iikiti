<?php

declare(strict_types=1);

namespace iikiti\CMS\Notification\Message;

final readonly class PruneNotificationsMessage
{
	public function __construct(
		public int $retentionDays = 90,
	) {
	}
}
