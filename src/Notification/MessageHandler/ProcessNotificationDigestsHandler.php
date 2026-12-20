<?php

declare(strict_types=1);

namespace iikiti\CMS\Notification\MessageHandler;

use iikiti\CMS\Notification\Digest\NotificationDigestProcessor;
use iikiti\CMS\Notification\Message\ProcessNotificationDigestsMessage;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class ProcessNotificationDigestsHandler
{
	public function __construct(
		private NotificationDigestProcessor $processor,
	) {
	}

	public function __invoke(ProcessNotificationDigestsMessage $message): void
	{
		$this->processor->processDue($message->limit);
	}
}
