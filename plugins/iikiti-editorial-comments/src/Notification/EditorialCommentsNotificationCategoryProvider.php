<?php

declare(strict_types=1);

namespace iikiti\Extension\EditorialComments\Notification;

use iikiti\CMS\Notification\NotificationCadence;
use iikiti\CMS\Notification\NotificationCategoryDefinition;
use iikiti\CMS\Notification\NotificationCategoryProviderInterface;

final readonly class EditorialCommentsNotificationCategoryProvider implements NotificationCategoryProviderInterface
{
	public function getNotificationCategories(): array
	{
		return [
			new NotificationCategoryDefinition(
				key: 'editorial.mention',
				label: 'Editorial @Mentions',
				description: 'Alerts when someone @mentions you in an editorial review thread.',
				group: 'Editorial',
				defaultChannels: [
					'in_app' => NotificationCadence::Instant,
					'email' => NotificationCadence::Instant,
					'web_push' => NotificationCadence::Off,
				],
			),
			new NotificationCategoryDefinition(
				key: 'editorial.reply',
				label: 'Editorial Thread Replies',
				description: 'Alerts when someone replies to an editorial review thread you participate in.',
				group: 'Editorial',
				defaultChannels: [
					'in_app' => NotificationCadence::Instant,
					'email' => NotificationCadence::Instant,
					'web_push' => NotificationCadence::Off,
				],
			),
		];
	}
}
