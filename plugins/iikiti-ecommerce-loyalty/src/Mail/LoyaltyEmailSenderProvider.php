<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceLoyalty\Mail;

use iikiti\CMS\Mail\EmailCategory;
use iikiti\CMS\Mail\EmailSenderDescriptor;
use iikiti\CMS\Mail\EmailSenderProviderInterface;
use iikiti\Extension\EcommerceLoyalty\EcommerceLoyaltyBundle;

final readonly class LoyaltyEmailSenderProvider implements EmailSenderProviderInterface
{
	public const string TIER_UPGRADED = 'ecommerce.loyalty_tier_upgraded';
	public const string POINTS_EXPIRING = 'ecommerce.loyalty_points_expiring';

	/** @return list<EmailSenderDescriptor> */
	#[\Override]
	public function getEmailSenders(): array
	{
		return [
			new EmailSenderDescriptor(
				key: self::TIER_UPGRADED,
				label: 'Loyalty VIP Tier Upgraded',
				ownerPlugin: EcommerceLoyaltyBundle::PLUGIN_SLUG,
				category: EmailCategory::Transactional,
				critical: false,
				variables: [
					'tier_name' => ['type' => 'string', 'label' => 'VIP Tier Name'],
				],
				defaultSubject: 'You reached {{ tier_name }}!',
				defaultTextTemplate: '@EcommerceLoyalty/mail/loyalty_tier_upgraded.txt.twig',
				sampleContext: ['tier_name' => 'Gold'],
			),
			new EmailSenderDescriptor(
				key: self::POINTS_EXPIRING,
				label: 'Loyalty Points Expiring Soon',
				ownerPlugin: EcommerceLoyaltyBundle::PLUGIN_SLUG,
				category: EmailCategory::Transactional,
				critical: false,
				variables: [
					'points_name' => ['type' => 'string', 'label' => 'Points Name'],
					'points_expiring' => ['type' => 'string', 'label' => 'Expiring Points'],
					'expires_at' => ['type' => 'string', 'label' => 'Expires At'],
				],
				defaultSubject: 'Your {{ points_name }} are expiring soon',
				defaultTextTemplate: '@EcommerceLoyalty/mail/loyalty_points_expiring.txt.twig',
				sampleContext: ['points_name' => 'Points', 'points_expiring' => '500', 'expires_at' => '2027-01-10'],
			),
		];
	}
}
