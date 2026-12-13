<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceWishlists\Mail;

use iikiti\CMS\Mail\EmailCategory;
use iikiti\CMS\Mail\EmailSenderDescriptor;
use iikiti\CMS\Mail\EmailSenderProviderInterface;
use iikiti\Extension\EcommerceWishlists\EcommerceWishlistsBundle;

final readonly class WishlistsEmailSenderProvider implements EmailSenderProviderInterface
{
	/** @return list<EmailSenderDescriptor> */
	#[\Override]
	public function getEmailSenders(): array
	{
		return [
			new EmailSenderDescriptor(
				key: 'ecommerce.back_in_stock.alert',
				label: 'Back-in-Stock Restock Alert',
				ownerPlugin: EcommerceWishlistsBundle::PLUGIN_SLUG,
				category: EmailCategory::Transactional,
				critical: false,
				variables: [
					'variant_id' => ['type' => 'int', 'label' => 'Variant ID'],
				],
				defaultSubject: 'An item you wanted is back in stock',
				defaultTextTemplate: '@EcommerceWishlists/mail/back_in_stock/alert.txt.twig',
				sampleContext: [
					'variant_id' => 101,
				],
			),
		];
	}
}
