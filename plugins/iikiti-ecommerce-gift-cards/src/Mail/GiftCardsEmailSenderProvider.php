<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceGiftCards\Mail;

use iikiti\CMS\Mail\EmailCategory;
use iikiti\CMS\Mail\EmailSenderDescriptor;
use iikiti\CMS\Mail\EmailSenderProviderInterface;
use iikiti\Extension\EcommerceGiftCards\EcommerceGiftCardsBundle;

final readonly class GiftCardsEmailSenderProvider implements EmailSenderProviderInterface
{
	/** @return list<EmailSenderDescriptor> */
	#[\Override]
	public function getEmailSenders(): array
	{
		return [
			new EmailSenderDescriptor(
				key: 'ecommerce.gift_card.issued',
				label: 'Gift Card Issued',
				ownerPlugin: EcommerceGiftCardsBundle::PLUGIN_SLUG,
				category: EmailCategory::Transactional,
				critical: true,
				variables: [
					'code' => ['type' => 'string', 'label' => 'Gift Card Code'],
					'amount' => ['type' => 'string', 'label' => 'Amount'],
					'currency' => ['type' => 'string', 'label' => 'Currency'],
					'expires_at' => ['type' => 'string', 'label' => 'Expires At'],
				],
				defaultSubject: 'Your gift card has arrived',
				defaultTextTemplate: '@EcommerceGiftCards/mail/gift_card/issued.txt.twig',
				sampleContext: [
					'code' => 'ABCD-EFGH-JKLM-NPQR',
					'amount' => '50.00',
					'currency' => 'USD',
					'expires_at' => 'Never',
				],
			),
		];
	}
}
