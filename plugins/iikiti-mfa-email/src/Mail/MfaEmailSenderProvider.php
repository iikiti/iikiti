<?php

declare(strict_types=1);

namespace iikiti\Extension\MfaEmail\Mail;

use iikiti\CMS\Mail\EmailCategory;
use iikiti\CMS\Mail\EmailSenderDescriptor;
use iikiti\CMS\Mail\EmailSenderProviderInterface;

final class MfaEmailSenderProvider implements EmailSenderProviderInterface
{
	public const string MFA_CODE = 'mfa.code';

	public function getEmailSenders(): array
	{
		return [
			new EmailSenderDescriptor(
				key: self::MFA_CODE,
				label: 'MFA Verification Code',
				ownerPlugin: 'iikiti-mfa-email',
				category: EmailCategory::Security,
				critical: true,
				variables: [
					'code' => ['type' => 'string', 'label' => 'Verification Code', 'required' => true],
				],
				defaultSubject: 'Your verification code',
				defaultTextTemplate: 'mail/mfa/code.txt.twig',
				sampleContext: [
					'code' => '123456',
				],
			),
		];
	}
}
