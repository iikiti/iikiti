<?php

declare(strict_types=1);

namespace iikiti\Extension\PrivacyDsar\Mail;

use iikiti\CMS\Mail\EmailCategory;
use iikiti\CMS\Mail\EmailSenderDescriptor;
use iikiti\CMS\Mail\EmailSenderProviderInterface;

final class DsarEmailSenderProvider implements EmailSenderProviderInterface
{
	public const string VERIFICATION = 'dsar.verification';
	public const string EXPORT_READY = 'dsar.export_ready';

	public function getEmailSenders(): array
	{
		return [
			new EmailSenderDescriptor(
				key: self::VERIFICATION,
				label: 'DSAR Verification Code',
				ownerPlugin: 'iikiti-privacy-dsar',
				category: EmailCategory::Security,
				critical: true,
				variables: [
					'requestType' => ['type' => 'string', 'label' => 'Request Type', 'required' => true],
					'verificationToken' => ['type' => 'string', 'label' => 'Verification Token', 'required' => true],
				],
				defaultSubject: 'Verify your privacy data request',
				defaultTextTemplate: 'mail/dsar/verification.txt.twig',
				sampleContext: [
					'requestType' => 'export',
					'verificationToken' => 'sample-token-1234',
				],
			),
			new EmailSenderDescriptor(
				key: self::EXPORT_READY,
				label: 'DSAR Export Ready',
				ownerPlugin: 'iikiti-privacy-dsar',
				category: EmailCategory::Transactional,
				critical: false,
				variables: [
					'requestType' => ['type' => 'string', 'label' => 'Request Type', 'required' => true],
					'downloadToken' => ['type' => 'string', 'label' => 'Download Token', 'required' => true],
					'expiresAt' => ['type' => 'string', 'label' => 'Expiration Time', 'required' => true],
				],
				defaultSubject: 'Your privacy data export is ready',
				defaultTextTemplate: 'mail/dsar/export_ready.txt.twig',
				sampleContext: [
					'requestType' => 'export',
					'downloadToken' => 'sample-download-token',
					'expiresAt' => '2026-12-19T12:00:00+00:00',
				],
			),
		];
	}
}
