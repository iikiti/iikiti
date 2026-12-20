<?php

declare(strict_types=1);

namespace iikiti\CMS\Notification;

use iikiti\CMS\Entity\Notification\Notification;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

#[AutoconfigureTag('iikiti.notification.channel')]
interface NotificationChannelInterface
{
	public function getKey(): string;

	public function getLabel(): string;

	public function supportsDigest(): bool;

	public function isAvailableForSite(?Site $site): bool;

	public function deliver(NotificationMessage $message, User $recipient, ?Notification $storedNotification = null): NotificationDeliveryResult;
}
