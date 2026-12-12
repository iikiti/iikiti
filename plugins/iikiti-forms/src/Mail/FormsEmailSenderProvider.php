<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Mail;

use iikiti\CMS\Mail\EmailCategory;
use iikiti\CMS\Mail\EmailSenderDescriptor;
use iikiti\CMS\Mail\EmailSenderProviderInterface;

final class FormsEmailSenderProvider implements EmailSenderProviderInterface
{
	public const string NOTIFICATION = 'forms.notification';
	public const string DELIVERY_FAILURE_ALERT = 'forms.delivery_failure_alert';

	public function getEmailSenders(): array
	{
		return [
			new EmailSenderDescriptor(
				key: self::NOTIFICATION,
				label: 'Form Submission Notification',
				ownerPlugin: 'iikiti-forms',
				category: EmailCategory::Transactional,
				critical: false,
				variables: [
					'formSlug' => ['type' => 'string', 'label' => 'Form Slug', 'required' => true],
					'submissionId' => ['type' => 'integer', 'label' => 'Submission ID', 'required' => false],
					'bodyText' => ['type' => 'string', 'label' => 'Notification Body', 'required' => false],
				],
				defaultSubject: 'Form Submission',
				defaultTextTemplate: 'mail/forms/notification.txt.twig',
				sampleContext: [
					'formSlug' => 'contact',
					'submissionId' => 42,
					'bodyText' => 'New form submission received.',
				],
			),
			new EmailSenderDescriptor(
				key: self::DELIVERY_FAILURE_ALERT,
				label: 'Form Delivery Failure Alert',
				ownerPlugin: 'iikiti-forms',
				category: EmailCategory::System,
				critical: false,
				variables: [
					'channelType' => ['type' => 'string', 'label' => 'Channel Type', 'required' => true],
					'deliveryId' => ['type' => 'integer', 'label' => 'Delivery ID', 'required' => true],
					'submissionId' => ['type' => 'string', 'label' => 'Submission ID', 'required' => false],
					'error' => ['type' => 'string', 'label' => 'Last Error', 'required' => true],
				],
				defaultSubject: '[iikiti] Permanent {{ channelType }} delivery failure (#{{ deliveryId }})',
				defaultTextTemplate: 'mail/forms/delivery_failure_alert.txt.twig',
				sampleContext: [
					'channelType' => 'email',
					'deliveryId' => 17,
					'submissionId' => '42',
					'error' => 'Connection timed out',
				],
			),
		];
	}
}
