<?php

declare(strict_types=1);

namespace iikiti\Extension\Directory\Mail;

use iikiti\CMS\Mail\EmailCategory;
use iikiti\CMS\Mail\EmailSenderDescriptor;
use iikiti\CMS\Mail\EmailSenderProviderInterface;
use iikiti\Extension\Directory\DirectoryBundle;

final readonly class DirectoryEmailSenderProvider implements EmailSenderProviderInterface
{
	public function getEmailSenders(): array
	{
		return [
			new EmailSenderDescriptor(
				key: 'directory.submission_received',
				label: 'Directory Submission Received',
				ownerPlugin: DirectoryBundle::PLUGIN_SLUG,
				category: EmailCategory::Transactional,
				critical: false,
				variables: [
					'entryTitle' => ['type' => 'string', 'label' => 'Listing Title', 'required' => true],
					'profileTitle' => ['type' => 'string', 'label' => 'Submission Profile', 'required' => true],
					'publishState' => ['type' => 'string', 'label' => 'Workflow State', 'required' => true],
					'ownerEditToken' => ['type' => 'string', 'label' => 'Owner Edit Token', 'required' => false],
					'ownerEditExpiresAt' => ['type' => 'string', 'label' => 'Token Expiry', 'required' => false],
				],
				defaultSubject: 'Your listing "{{ entryTitle }}" has been received',
				defaultTextTemplate: '@Directory/email/submission_received.txt.twig',
				defaultHtmlTemplate: '@Directory/email/submission_received.html.twig',
				sampleContext: [
					'entryTitle' => 'Sample Coffee Shop',
					'profileTitle' => 'Business Directory Intake',
					'publishState' => 'in_review',
					'ownerEditToken' => 'dir_edit1.sample.9999999999.sig',
					'ownerEditExpiresAt' => '2027-01-26T00:00:00+00:00',
				],
			),
		];
	}
}
