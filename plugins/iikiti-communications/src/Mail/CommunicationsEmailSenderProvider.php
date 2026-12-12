<?php

declare(strict_types=1);

namespace iikiti\Extension\Communications\Mail;

use iikiti\CMS\Mail\EmailCategory;
use iikiti\CMS\Mail\EmailSenderDescriptor;
use iikiti\CMS\Mail\EmailSenderProviderInterface;

final class CommunicationsEmailSenderProvider implements EmailSenderProviderInterface
{
	public const string DOUBLE_OPT_IN_CONFIRM = 'communications.double_opt_in_confirm';
	public const string NEWSLETTER = 'communications.newsletter';
	public const string DRIP_STEP = 'communications.drip_step';

	public function getEmailSenders(): array
	{
		return [
			new EmailSenderDescriptor(
				key: self::DOUBLE_OPT_IN_CONFIRM,
				label: 'Subscription Confirmation (Double Opt-In)',
				ownerPlugin: HubEmailSender::PLUGIN_SLUG,
				category: EmailCategory::Transactional,
				critical: false,
				variables: [
					'listName' => ['type' => 'string', 'label' => 'List Name', 'required' => true],
					'confirmUrl' => ['type' => 'string', 'label' => 'Confirmation URL', 'required' => true],
				],
				defaultSubject: 'Confirm your subscription to {{ listName }}',
				defaultTextTemplate: 'mail/communications/double_opt_in_confirm.txt.twig',
				sampleContext: [
					'listName' => 'Product Updates',
					'confirmUrl' => 'https://example.com/communications/confirm/sample-token',
				],
			),
			new EmailSenderDescriptor(
				key: self::NEWSLETTER,
				label: 'Newsletter Campaign',
				ownerPlugin: HubEmailSender::PLUGIN_SLUG,
				category: EmailCategory::Marketing,
				critical: false,
				variables: [
					'campaignName' => ['type' => 'string', 'label' => 'Campaign Name', 'required' => true],
					'bodyText' => ['type' => 'string', 'label' => 'Body Text', 'required' => false],
					'unsubscribeUrl' => ['type' => 'string', 'label' => 'Unsubscribe URL', 'required' => true],
					'preferencesUrl' => ['type' => 'string', 'label' => 'Preferences URL', 'required' => false],
					'postalAddress' => ['type' => 'string', 'label' => 'Postal Address', 'required' => true],
				],
				defaultSubject: '{{ campaignName }}',
				defaultTextTemplate: 'mail/communications/newsletter.txt.twig',
				sampleContext: [
					'campaignName' => 'Monthly Digest',
					'bodyText' => 'Here is the latest news.',
					'unsubscribeUrl' => 'https://example.com/communications/unsubscribe/sample',
					'preferencesUrl' => 'https://example.com/communications/preferences/sample',
					'postalAddress' => '123 Main St, Suite 100',
				],
			),
			new EmailSenderDescriptor(
				key: self::DRIP_STEP,
				label: 'Drip Campaign Step',
				ownerPlugin: HubEmailSender::PLUGIN_SLUG,
				category: EmailCategory::Marketing,
				critical: false,
				variables: [
					'campaignName' => ['type' => 'string', 'label' => 'Campaign Name', 'required' => true],
					'bodyText' => ['type' => 'string', 'label' => 'Body Text', 'required' => false],
					'unsubscribeUrl' => ['type' => 'string', 'label' => 'Unsubscribe URL', 'required' => true],
					'postalAddress' => ['type' => 'string', 'label' => 'Postal Address', 'required' => true],
				],
				defaultSubject: '{{ campaignName }}',
				defaultTextTemplate: 'mail/communications/drip_step.txt.twig',
				sampleContext: [
					'campaignName' => 'Welcome Series',
					'bodyText' => 'Welcome aboard!',
					'unsubscribeUrl' => 'https://example.com/communications/unsubscribe/sample',
					'postalAddress' => '123 Main St, Suite 100',
				],
			),
		];
	}
}
