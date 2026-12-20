<?php

declare(strict_types=1);

namespace iikiti\CMS\Notification;

use iikiti\CMS\Entity\Notification\Notification;
use iikiti\CMS\Entity\Object\User;

/**
 * Optional bridge implemented by `plugins/iikiti-web-push` to deliver
 * user-targeted web push notifications without coupling core to the plugin.
 */
interface WebPushNotificationBridgeInterface
{
	public function isAvailableForSite(int $siteId): bool;

	public function sendToUser(User $recipient, NotificationMessage $message, ?Notification $storedNotification = null): NotificationDeliveryResult;
}
