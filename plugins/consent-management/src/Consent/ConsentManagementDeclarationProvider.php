<?php

declare(strict_types=1);

namespace iikiti\Extension\ConsentManagement\Consent;

use iikiti\CMS\Consent\ConsentCategory;
use iikiti\CMS\Consent\ConsentDeclarationProviderInterface;
use iikiti\CMS\Consent\ConsentPluginDeclaration;
use iikiti\CMS\Consent\CookieDeclaration;
use iikiti\CMS\Consent\StorageKeyDeclaration;

final readonly class ConsentManagementDeclarationProvider implements ConsentDeclarationProviderInterface
{
	public function getPluginSlug(): string
	{
		return 'consent-management';
	}

	public function getConsentDeclarations(): ConsentPluginDeclaration
	{
		return new ConsentPluginDeclaration(
			pluginSlug: 'consent-management',
			cookies: [
				new CookieDeclaration(
					namePattern: 'iikiti_consent_sid',
					category: ConsentCategory::NECESSARY,
					purpose: 'HMAC-signed anonymous consent session identifier',
					serviceKey: 'consent-management',
					duration: '365d',
					httpOnly: true,
					sameSite: 'Lax',
				),
			],
			storageKeys: [
				new StorageKeyDeclaration(
					storage: 'localStorage',
					keyPattern: 'iikiti:consent*',
					category: ConsentCategory::NECESSARY,
					purpose: 'Cached visitor consent preferences and policy version',
					serviceKey: 'consent-management',
				),
			],
		);
	}
}
