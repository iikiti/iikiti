<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceSubscriptions\Mail;

use iikiti\CMS\Mail\EmailCategory;
use iikiti\CMS\Mail\EmailSenderDescriptor;
use iikiti\CMS\Mail\EmailSenderProviderInterface;

final class EcommerceSubscriptionsEmailSenderProvider implements EmailSenderProviderInterface
{
	public const string STARTED = 'ecommerce.subscription_started';
	public const string RENEWED = 'ecommerce.subscription_renewed';
	public const string RENEWAL_FAILED = 'ecommerce.subscription_renewal_failed';
	public const string DUNNING_REMINDER = 'ecommerce.subscription_dunning_reminder';
	public const string DUNNING_FINAL_WARNING = 'ecommerce.subscription_dunning_final_warning';
	public const string RECOVERED = 'ecommerce.subscription_recovered';
	public const string SUSPENDED = 'ecommerce.subscription_suspended';
	public const string EXPIRED = 'ecommerce.subscription_expired';
	public const string CANCELLED = 'ecommerce.subscription_cancelled';

	public const array DUNNING_ALLOWED_SENDERS = [
		self::RENEWAL_FAILED,
		self::DUNNING_REMINDER,
		self::DUNNING_FINAL_WARNING,
	];

	public function getEmailSenders(): array
	{
		$dunningVars = [
			'subscriptionId' => ['type' => 'integer', 'label' => 'Subscription ID', 'required' => true],
			'planName' => ['type' => 'string', 'label' => 'Plan Name', 'required' => false],
			'amountFormatted' => ['type' => 'string', 'label' => 'Amount Formatted', 'required' => false],
			'currencyCode' => ['type' => 'string', 'label' => 'Currency Code', 'required' => false],
			'attemptNumber' => ['type' => 'integer', 'label' => 'Attempt Number', 'required' => false],
			'maxAttempts' => ['type' => 'integer', 'label' => 'Max Attempts', 'required' => false],
			'nextRetryDate' => ['type' => 'string', 'label' => 'Next Retry Date', 'required' => false],
			'gracePeriodEndsAt' => ['type' => 'string', 'label' => 'Grace Period Ends At', 'required' => false],
			'cardUpdateUrl' => ['type' => 'string', 'label' => 'Card Update URL', 'required' => false],
			'failureReason' => ['type' => 'string', 'label' => 'Failure Reason', 'required' => false],
		];

		$dunningSample = [
			'subscriptionId' => 10,
			'planName' => 'Pro Monthly',
			'amountFormatted' => 'USD 29.00',
			'currencyCode' => 'USD',
			'attemptNumber' => 1,
			'maxAttempts' => 4,
			'nextRetryDate' => '2026-12-22 14:00 UTC',
			'gracePeriodEndsAt' => '2027-01-02 14:00 UTC',
			'cardUpdateUrl' => 'https://example.com/account/subscriptions/update-payment/sample-token',
			'failureReason' => 'Insufficient funds',
		];

		return [
			new EmailSenderDescriptor(
				key: self::STARTED,
				label: 'Subscription Started',
				ownerPlugin: 'iikiti-ecommerce-subscriptions',
				category: EmailCategory::Transactional,
				critical: false,
				variables: [
					'subscriptionId' => ['type' => 'integer', 'label' => 'Subscription ID', 'required' => true],
				],
				defaultSubject: 'Your subscription is now active',
				defaultTextTemplate: 'mail/ecommerce/subscription_started.txt.twig',
				sampleContext: ['subscriptionId' => 10],
			),
			new EmailSenderDescriptor(
				key: self::RENEWED,
				label: 'Subscription Renewed',
				ownerPlugin: 'iikiti-ecommerce-subscriptions',
				category: EmailCategory::Transactional,
				critical: false,
				variables: [
					'subscriptionId' => ['type' => 'integer', 'label' => 'Subscription ID', 'required' => true],
				],
				defaultSubject: 'Your subscription has been renewed',
				defaultTextTemplate: 'mail/ecommerce/subscription_renewed.txt.twig',
				sampleContext: ['subscriptionId' => 10],
			),
			new EmailSenderDescriptor(
				key: self::RENEWAL_FAILED,
				label: 'Subscription Renewal Failed (Grace Started)',
				ownerPlugin: 'iikiti-ecommerce-subscriptions',
				category: EmailCategory::Transactional,
				critical: false,
				variables: $dunningVars,
				defaultSubject: 'Action required: payment failed for {{ planName }}',
				defaultTextTemplate: 'mail/ecommerce/subscription_renewal_failed.txt.twig',
				defaultHtmlTemplate: 'mail/ecommerce/subscription_renewal_failed.html.twig',
				sampleContext: $dunningSample,
			),
			new EmailSenderDescriptor(
				key: self::DUNNING_REMINDER,
				label: 'Subscription Payment Retry Reminder',
				ownerPlugin: 'iikiti-ecommerce-subscriptions',
				category: EmailCategory::Transactional,
				critical: false,
				variables: $dunningVars,
				defaultSubject: 'Reminder: please update payment method for {{ planName }}',
				defaultTextTemplate: 'mail/ecommerce/subscription_dunning_reminder.txt.twig',
				defaultHtmlTemplate: 'mail/ecommerce/subscription_dunning_reminder.html.twig',
				sampleContext: ['attemptNumber' => 2] + $dunningSample,
			),
			new EmailSenderDescriptor(
				key: self::DUNNING_FINAL_WARNING,
				label: 'Subscription Final Payment Warning',
				ownerPlugin: 'iikiti-ecommerce-subscriptions',
				category: EmailCategory::Transactional,
				critical: false,
				variables: $dunningVars,
				defaultSubject: 'Final notice: your {{ planName }} access expires soon',
				defaultTextTemplate: 'mail/ecommerce/subscription_dunning_final_warning.txt.twig',
				defaultHtmlTemplate: 'mail/ecommerce/subscription_dunning_final_warning.html.twig',
				sampleContext: ['attemptNumber' => 4] + $dunningSample,
			),
			new EmailSenderDescriptor(
				key: self::RECOVERED,
				label: 'Subscription Payment Recovered',
				ownerPlugin: 'iikiti-ecommerce-subscriptions',
				category: EmailCategory::Transactional,
				critical: false,
				variables: $dunningVars,
				defaultSubject: 'Thank you: your {{ planName }} subscription is back on track',
				defaultTextTemplate: 'mail/ecommerce/subscription_recovered.txt.twig',
				defaultHtmlTemplate: 'mail/ecommerce/subscription_recovered.html.twig',
				sampleContext: $dunningSample,
			),
			new EmailSenderDescriptor(
				key: self::SUSPENDED,
				label: 'Subscription Suspended (Unpaid)',
				ownerPlugin: 'iikiti-ecommerce-subscriptions',
				category: EmailCategory::Transactional,
				critical: false,
				variables: $dunningVars,
				defaultSubject: 'Your {{ planName }} subscription has been paused',
				defaultTextTemplate: 'mail/ecommerce/subscription_suspended.txt.twig',
				defaultHtmlTemplate: 'mail/ecommerce/subscription_suspended.html.twig',
				sampleContext: $dunningSample,
			),
			new EmailSenderDescriptor(
				key: self::EXPIRED,
				label: 'Subscription Expired (Unpaid)',
				ownerPlugin: 'iikiti-ecommerce-subscriptions',
				category: EmailCategory::Transactional,
				critical: false,
				variables: $dunningVars,
				defaultSubject: 'Your {{ planName }} subscription has expired',
				defaultTextTemplate: 'mail/ecommerce/subscription_expired.txt.twig',
				defaultHtmlTemplate: 'mail/ecommerce/subscription_expired.html.twig',
				sampleContext: $dunningSample,
			),
			new EmailSenderDescriptor(
				key: self::CANCELLED,
				label: 'Subscription Cancelled',
				ownerPlugin: 'iikiti-ecommerce-subscriptions',
				category: EmailCategory::Transactional,
				critical: false,
				variables: [
					'subscriptionId' => ['type' => 'integer', 'label' => 'Subscription ID', 'required' => true],
				],
				defaultSubject: 'Your subscription has been cancelled',
				defaultTextTemplate: 'mail/ecommerce/subscription_cancelled.txt.twig',
				sampleContext: ['subscriptionId' => 10],
			),
		];
	}
}
