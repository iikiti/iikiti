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
	public const string DRAFT_RESUME_LINK = 'forms.draft_resume_link';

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
			new EmailSenderDescriptor(
				key: self::DRAFT_RESUME_LINK,
				label: 'Form Save-and-Resume Link',
				ownerPlugin: 'iikiti-forms',
				category: EmailCategory::Transactional,
				critical: false,
				variables: [
					'formTitle' => ['type' => 'string', 'label' => 'Form Title', 'required' => true],
					'formSlug' => ['type' => 'string', 'label' => 'Form Slug', 'required' => true],
					'resumeUrl' => ['type' => 'string', 'label' => 'Resume URL', 'required' => true],
					'expiresAt' => ['type' => 'string', 'label' => 'Expiration Timestamp', 'required' => true],
				],
				defaultSubject: 'Resume your draft for {{ formTitle }}',
				defaultTextTemplate: 'mail/forms/draft_resume_link.txt.twig',
				defaultHtmlTemplate: 'mail/forms/draft_resume_link.html.twig',
				sampleContext: [
					'formTitle' => 'Sample Application Form',
					'formSlug' => 'application',
					'resumeUrl' => 'https://example.test/forms/application#iikiti_draft=sampletoken',
					'expiresAt' => '2026-12-31T23:59:59+00:00',
				],
			),
		];
	}
}
