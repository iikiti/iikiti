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
	public const string CANCELLED = 'ecommerce.subscription_cancelled';

	public function getEmailSenders(): array
	{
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
				label: 'Subscription Renewal Failed',
				ownerPlugin: 'iikiti-ecommerce-subscriptions',
				category: EmailCategory::Transactional,
				critical: false,
				variables: [
					'subscriptionId' => ['type' => 'integer', 'label' => 'Subscription ID', 'required' => true],
				],
				defaultSubject: 'Action required: subscription renewal failed',
				defaultTextTemplate: 'mail/ecommerce/subscription_renewal_failed.txt.twig',
				sampleContext: ['subscriptionId' => 10],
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
