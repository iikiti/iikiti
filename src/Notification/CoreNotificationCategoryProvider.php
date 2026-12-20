<?php

declare(strict_types=1);

namespace iikiti\CMS\Notification;

final readonly class CoreNotificationCategoryProvider implements NotificationCategoryProviderInterface
{
	public function getNotificationCategories(): array
	{
		return [
			new NotificationCategoryDefinition(
				key: 'workflow.task_assigned',
				label: 'Workflow Task Assigned',
				description: 'Alerts when a workflow review or approval task is assigned to you or your role.',
				group: 'Workflow',
				defaultChannels: [
					'in_app' => NotificationCadence::Instant,
					'email' => NotificationCadence::Instant,
					'web_push' => NotificationCadence::Off,
				],
			),
			new NotificationCategoryDefinition(
				key: 'workflow.completed',
				label: 'Workflow Completed',
				description: 'Alerts when a workflow instance you participate in completes.',
				group: 'Workflow',
				defaultChannels: [
					'in_app' => NotificationCadence::Instant,
					'email' => NotificationCadence::Instant,
					'web_push' => NotificationCadence::Off,
				],
			),
			new NotificationCategoryDefinition(
				key: 'pipeline.alert',
				label: 'Pipeline Alerts',
				description: 'In-app notifications emitted by Visual Pipelines actions.',
				group: 'Automation',
				defaultChannels: [
					'in_app' => NotificationCadence::Instant,
					'email' => NotificationCadence::Off,
					'web_push' => NotificationCadence::Off,
				],
			),
			new NotificationCategoryDefinition(
				key: 'system.general',
				label: 'System Notifications',
				description: 'General operational and system alerts.',
				group: 'System',
				defaultChannels: [
					'in_app' => NotificationCadence::Instant,
					'email' => NotificationCadence::Daily,
					'web_push' => NotificationCadence::Off,
				],
			),
		];
	}
}
