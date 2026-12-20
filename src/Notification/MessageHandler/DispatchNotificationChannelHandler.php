<?php

declare(strict_types=1);

namespace iikiti\CMS\Notification\MessageHandler;

use iikiti\CMS\Entity\Notification\Notification;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Notification\Message\DispatchNotificationChannelMessage;
use iikiti\CMS\Notification\NotificationChannelRegistry;
use iikiti\CMS\Notification\NotificationMessage;
use iikiti\CMS\Notification\NotificationSeverity;
use iikiti\CMS\Repository\Notification\NotificationRepository;
use iikiti\CMS\Repository\Object\UserRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class DispatchNotificationChannelHandler
{
	public function __construct(
		private NotificationRepository $notifications,
		private UserRepository $users,
		private NotificationChannelRegistry $channels,
	) {
	}

	public function __invoke(DispatchNotificationChannelMessage $message): void
	{
		$channel = $this->channels->get($message->channel);
		if (null === $channel) {
			return;
		}

		$notification = $this->notifications->find($message->notificationId);
		if (!$notification instanceof Notification) {
			return;
		}

		// Defense-in-depth ownership check.
		if ($notification->getRecipientUserId() !== $message->recipientUserId) {
			return;
		}

		$recipient = $this->users->find($message->recipientUserId);
		if (!$recipient instanceof User || !$recipient->isActive()) {
			return;
		}

		$dto = new NotificationMessage(
			category: $notification->getCategory(),
			title: $notification->getTitle(),
			body: $notification->getBody(),
			recipientUserIds: [$message->recipientUserId],
			siteId: $notification->getSiteId(),
			severity: NotificationSeverity::tryFrom($notification->getSeverity()) ?? NotificationSeverity::Info,
			actionUrl: $notification->getActionUrl(),
			entityType: $notification->getEntityType(),
			entityId: $notification->getEntityId(),
			actorUserId: $notification->getActorUserId(),
			payload: $notification->getPayload(),
			dedupeKey: $notification->getDedupeKey(),
		);

		$result = $channel->deliver($dto, $recipient, $notification);
		if (!$result->sent && !in_array($result->reason, ['no_recipient_email', 'no_active_subscriptions', 'web_push_unavailable', 'duplicate', 'already_stored', 'invalid_recipient'], true)) {
			throw new \RuntimeException(sprintf('Failed to deliver notification #%d via channel "%s": %s', $message->notificationId, $message->channel, $result->reason ?? 'unknown_error'));
		}
	}
}
