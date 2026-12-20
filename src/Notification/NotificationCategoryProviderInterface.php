<?php

declare(strict_types=1);

namespace iikiti\CMS\Notification;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

#[AutoconfigureTag('iikiti.notification.category_provider')]
interface NotificationCategoryProviderInterface
{
	/**
	 * @return list<NotificationCategoryDefinition>
	 */
	public function getNotificationCategories(): array;
}
