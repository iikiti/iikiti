<?php

declare(strict_types=1);

namespace iikiti\Extension\DamEnrichment\Notification;

use iikiti\CMS\Notification\NotificationCadence;
use iikiti\CMS\Notification\NotificationCategoryDefinition;
use iikiti\CMS\Notification\NotificationCategoryProviderInterface;

final readonly class DamEnrichmentNotificationCategoryProvider implements NotificationCategoryProviderInterface
{
	public function getNotificationCategories(): array
	{
		return [
			new NotificationCategoryDefinition(
				key: 'dam.enrichment_review',
				label: 'DAM Enrichment Reviews',
				description: 'Alerts when AI-proposed digital asset metadata is ready for review.',
				group: 'Assets & DAM',
				defaultChannels: [
					'in_app' => NotificationCadence::Instant,
					'email' => NotificationCadence::Daily,
					'web_push' => NotificationCadence::Off,
				],
			),
		];
	}
}
