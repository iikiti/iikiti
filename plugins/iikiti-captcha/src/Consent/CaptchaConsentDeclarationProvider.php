<?php

declare(strict_types=1);

namespace iikiti\Extension\Captcha\Consent;

use iikiti\CMS\Consent\ConsentCategory;
use iikiti\CMS\Consent\ConsentDeclarationProviderInterface;
use iikiti\CMS\Consent\ConsentPluginDeclaration;
use iikiti\CMS\Consent\ServiceDeclaration;

final readonly class CaptchaConsentDeclarationProvider implements ConsentDeclarationProviderInterface
{
	#[\Override]
	public function getPluginSlug(): string
	{
		return 'iikiti-captcha';
	}

	#[\Override]
	public function getConsentDeclarations(): ConsentPluginDeclaration
	{
		return new ConsentPluginDeclaration(
			pluginSlug: 'iikiti-captcha',
			services: [
				new ServiceDeclaration(
					key: 'google_recaptcha',
					label: 'Google reCAPTCHA',
					category: ConsentCategory::NECESSARY,
					purpose: 'Protects public forms and comment submissions against automated abuse and spam.',
					domains: ['www.google.com', 'www.gstatic.com'],
				),
				new ServiceDeclaration(
					key: 'cloudflare_turnstile',
					label: 'Cloudflare Turnstile',
					category: ConsentCategory::NECESSARY,
					purpose: 'Protects public forms and comment submissions against automated abuse and spam.',
					domains: ['challenges.cloudflare.com'],
				),
				new ServiceDeclaration(
					key: 'hcaptcha',
					label: 'hCaptcha',
					category: ConsentCategory::NECESSARY,
					purpose: 'Protects public forms and comment submissions against automated abuse and spam.',
					domains: ['js.hcaptcha.com'],
				),
			],
		);
	}
}
