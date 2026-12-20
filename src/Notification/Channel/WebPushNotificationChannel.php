<?php

declare(strict_types=1);

namespace iikiti\CMS\Notification\Channel;

use iikiti\CMS\Entity\Notification\Notification;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Notification\NotificationChannelInterface;
use iikiti\CMS\Notification\NotificationDeliveryResult;
use iikiti\CMS\Notification\NotificationMessage;
use iikiti\CMS\Notification\WebPushNotificationBridgeInterface;

/**
 * Delegates user-targeted Web Push notifications to an optional
 * {@see WebPushNotificationBridgeInterface} (implemented by `iikiti-web-push`).
 */
final readonly class WebPushNotificationChannel implements NotificationChannelInterface
{
	public function __construct(
		private ?WebPushNotificationBridgeInterface $bridge = null,
	) {
	}

	public function getKey(): string
	{
		return 'web_push';
	}

	public function getLabel(): string
	{
		return 'Web Push';
	}

	public function supportsDigest(): bool
	{
		return false;
	}

	public function isAvailableForSite(?Site $site): bool
	{
		if (null === $this->bridge) {
			return false;
		}
		$siteId = null !== $site && null !== $site->getId() ? (int) $site->getId() : 0;

		return $this->bridge->isAvailableForSite($siteId);
	}

	public function deliver(NotificationMessage $message, User $recipient, ?Notification $storedNotification = null): NotificationDeliveryResult
	{
		if (null === $this->bridge || !$this->bridge->isAvailableForSite($message->siteId)) {
			return new NotificationDeliveryResult(false, $this->getKey(), 'web_push_unavailable');
		}

		return $this->bridge->sendToUser($recipient, $message, $storedNotification);
	}
}
