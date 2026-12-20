<?php

declare(strict_types=1);

namespace iikiti\CMS\Notification;

use iikiti\CMS\Mail\EmailCategory;
use iikiti\CMS\Mail\EmailSenderDescriptor;
use iikiti\CMS\Mail\EmailSenderProviderInterface;

final readonly class NotificationEmailSenderProvider implements EmailSenderProviderInterface
{
	public const string INSTANT = 'core.notification_instant';
	public const string DIGEST = 'core.notification_digest';

	public function getEmailSenders(): array
	{
		return [
			new EmailSenderDescriptor(
				key: self::INSTANT,
				label: 'In-App Notification (Instant Email)',
				ownerPlugin: 'core',
				category: EmailCategory::Transactional,
				critical: false,
				variables: [
					'category' => ['type' => 'string', 'label' => 'Category'],
					'title' => ['type' => 'string', 'label' => 'Title', 'required' => true],
					'body' => ['type' => 'string', 'label' => 'Body', 'required' => true],
					'actionUrl' => ['type' => 'string', 'label' => 'Action URL'],
					'severity' => ['type' => 'string', 'label' => 'Severity'],
				],
				defaultSubject: '{{ title }}',
				defaultTextTemplate: 'mail/core/notification_instant.txt.twig',
				sampleContext: [
					'category' => 'workflow.task_assigned',
					'title' => 'Review pending page',
					'body' => 'You have a workflow task to review.',
					'actionUrl' => '/admin/#/workflows/tasks',
					'severity' => 'info',
				],
			),
			new EmailSenderDescriptor(
				key: self::DIGEST,
				label: 'Notification Digest (Daily / Weekly)',
				ownerPlugin: 'core',
				category: EmailCategory::Transactional,
				critical: false,
				variables: [
					'cadence' => ['type' => 'string', 'label' => 'Cadence', 'required' => true],
					'count' => ['type' => 'number', 'label' => 'Item count', 'required' => true],
					'items' => ['type' => 'list', 'label' => 'Notification items'],
				],
				defaultSubject: 'Your {{ cadence }} notification digest ({{ count }})',
				defaultTextTemplate: 'mail/core/notification_digest.txt.twig',
				sampleContext: [
					'cadence' => 'daily',
					'count' => 1,
					'items' => [
						['title' => 'Review pending page', 'body' => 'You have a task waiting.', 'actionUrl' => '/admin/#/workflows/tasks'],
					],
				],
			),
		];
	}
}
