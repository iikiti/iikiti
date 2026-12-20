<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCore\Notification;

use iikiti\CMS\Notification\NotificationCadence;
use iikiti\CMS\Notification\NotificationCategoryDefinition;
use iikiti\CMS\Notification\NotificationCategoryProviderInterface;

final readonly class EcommerceNotificationCategoryProvider implements NotificationCategoryProviderInterface
{
	public function getNotificationCategories(): array
	{
		return [
			new NotificationCategoryDefinition(
				key: 'ecommerce.order_placed',
				label: 'New E-Commerce Orders',
				description: 'Alerts for store managers when a new customer order is placed.',
				group: 'E-Commerce',
				defaultChannels: [
					'in_app' => NotificationCadence::Instant,
					'email' => NotificationCadence::Daily,
					'web_push' => NotificationCadence::Off,
				],
			),
		];
	}
}
