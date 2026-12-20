<?php

declare(strict_types=1);

namespace iikiti\CMS\Notification\MessageHandler;

use iikiti\CMS\Notification\Digest\PruneNotificationsTask;
use iikiti\CMS\Notification\Message\PruneNotificationsMessage;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class PruneNotificationsHandler
{
	public function __construct(
		private PruneNotificationsTask $task,
	) {
	}

	public function __invoke(PruneNotificationsMessage $message): void
	{
		$this->task->prune($message->retentionDays);
	}
}
