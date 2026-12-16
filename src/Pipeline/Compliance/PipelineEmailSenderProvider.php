<?php

declare(strict_types=1);

namespace iikiti\CMS\Pipeline\Compliance;

use iikiti\CMS\Mail\EmailCategory;
use iikiti\CMS\Mail\EmailSenderDescriptor;
use iikiti\CMS\Mail\EmailSenderProviderInterface;

final class PipelineEmailSenderProvider implements EmailSenderProviderInterface
{
	/**
	 * @return list<EmailSenderDescriptor>
	 */
	public function getEmailSenders(): array
	{
		return [
			new EmailSenderDescriptor(
				key: 'pipeline.notification',
				label: 'Pipeline Notification',
				ownerPlugin: 'core',
				category: EmailCategory::Transactional,
				critical: false,
				variables: [
					'subject' => ['type' => 'string', 'label' => 'Subject'],
					'body' => ['type' => 'string', 'label' => 'Body'],
				],
				defaultSubject: '{{ subject|default("Notification") }}',
				defaultTextTemplate: 'emails/pipeline_notification.txt.twig',
			),
		];
	}
}
