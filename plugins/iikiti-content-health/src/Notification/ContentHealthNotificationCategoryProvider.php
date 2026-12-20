<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentHealth\Notification;

use iikiti\CMS\Notification\NotificationCadence;
use iikiti\CMS\Notification\NotificationCategoryDefinition;
use iikiti\CMS\Notification\NotificationCategoryProviderInterface;

final readonly class ContentHealthNotificationCategoryProvider implements NotificationCategoryProviderInterface
{
	public function getNotificationCategories(): array
	{
		return [
			new NotificationCategoryDefinition(
				key: 'content_health.staleness',
				label: 'Content Staleness Reviews',
				description: 'Alerts when stale content is queued for editorial freshness review.',
				group: 'Content Health',
				defaultChannels: [
					'in_app' => NotificationCadence::Instant,
					'email' => NotificationCadence::Daily,
					'web_push' => NotificationCadence::Off,
				],
			),
		];
	}
}
