<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceLicensing\Mail;

use iikiti\CMS\Mail\EmailCategory;
use iikiti\CMS\Mail\EmailSenderDescriptor;
use iikiti\CMS\Mail\EmailSenderProviderInterface;
use iikiti\Extension\EcommerceLicensing\EcommerceLicensingBundle;

final class EcommerceLicensingEmailSenderProvider implements EmailSenderProviderInterface
{
	public const string LICENSE_ISSUED = 'license_issued';
	public const string LICENSE_REVOKED = 'license_revoked';

	#[\Override]
	public function getEmailSenders(): array
	{
		return [
			new EmailSenderDescriptor(
				key: self::LICENSE_ISSUED,
				label: 'Software License Issued',
				ownerPlugin: EcommerceLicensingBundle::PLUGIN_SLUG,
				category: EmailCategory::Transactional,
				critical: true,
				variables: [
					'masked_key' => ['type' => 'string', 'label' => 'Masked License Key', 'required' => true],
					'license_key' => ['type' => 'string', 'label' => 'License Key (only when policy enables email delivery)', 'required' => false],
					'order_number' => ['type' => 'string', 'label' => 'Order Number', 'required' => false],
					'expires_at' => ['type' => 'string', 'label' => 'Expires At', 'required' => false],
					'portal_hint' => ['type' => 'string', 'label' => 'Portal Access Hint', 'required' => false],
				],
				defaultSubject: 'Your software license is ready',
				defaultTextTemplate: '@EcommerceLicensing/mail/license_issued.txt.twig',
				sampleContext: [
					'masked_key' => 'LIC-****-****-****-****-ABCD',
					'license_key' => '',
					'order_number' => 'ORD-1001',
					'expires_at' => 'Perpetual',
					'portal_hint' => 'Sign in to your customer portal to view and manage your license key.',
				],
			),
			new EmailSenderDescriptor(
				key: self::LICENSE_REVOKED,
				label: 'Software License Revoked',
				ownerPlugin: EcommerceLicensingBundle::PLUGIN_SLUG,
				category: EmailCategory::Transactional,
				critical: false,
				variables: [
					'masked_key' => ['type' => 'string', 'label' => 'Masked License Key', 'required' => true],
					'reason' => ['type' => 'string', 'label' => 'Revocation Reason', 'required' => false],
				],
				defaultSubject: 'Software license revoked',
				defaultTextTemplate: '@EcommerceLicensing/mail/license_revoked.txt.twig',
				sampleContext: [
					'masked_key' => 'LIC-****-****-****-****-ABCD',
					'reason' => 'order_refunded',
				],
			),
		];
	}
}
