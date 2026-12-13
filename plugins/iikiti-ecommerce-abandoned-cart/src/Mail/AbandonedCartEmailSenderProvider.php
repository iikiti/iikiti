<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceAbandonedCart\Mail;

use iikiti\CMS\Mail\EmailCategory;
use iikiti\CMS\Mail\EmailSenderDescriptor;
use iikiti\CMS\Mail\EmailSenderProviderInterface;
use iikiti\Extension\EcommerceAbandonedCart\EcommerceAbandonedCartBundle;

final readonly class AbandonedCartEmailSenderProvider implements EmailSenderProviderInterface
{
	/** @return list<EmailSenderDescriptor> */
	#[\Override]
	public function getEmailSenders(): array
	{
		return [
			new EmailSenderDescriptor(
				key: 'ecommerce.abandoned_cart.reminder',
				label: 'Abandoned Cart Reminder',
				ownerPlugin: EcommerceAbandonedCartBundle::PLUGIN_SLUG,
				category: EmailCategory::Marketing,
				critical: false,
				variables: [
					'cart_id' => ['type' => 'int', 'label' => 'Cart ID'],
					'step_number' => ['type' => 'int', 'label' => 'Step Number'],
					'coupon_code' => ['type' => 'string', 'label' => 'Coupon Code'],
				],
				defaultSubject: 'You left items in your cart',
				defaultTextTemplate: '@EcommerceAbandonedCart/mail/abandoned_cart/reminder.txt.twig',
				sampleContext: [
					'cart_id' => 42,
					'step_number' => 1,
					'coupon_code' => 'REC-SAMPLE10',
				],
			),
		];
	}
}
