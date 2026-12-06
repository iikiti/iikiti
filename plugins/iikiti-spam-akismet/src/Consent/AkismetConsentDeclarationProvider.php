<?php

declare(strict_types=1);

namespace iikiti\Extension\SpamAkismet\Consent;

use iikiti\CMS\Consent\ConsentCategory;
use iikiti\CMS\Consent\ConsentDeclarationProviderInterface;
use iikiti\CMS\Consent\ConsentPluginDeclaration;
use iikiti\CMS\Consent\ServiceDeclaration;

final readonly class AkismetConsentDeclarationProvider implements ConsentDeclarationProviderInterface
{
	#[\Override]
	public function getPluginSlug(): string
	{
		return 'iikiti-spam-akismet';
	}

	#[\Override]
	public function getConsentDeclarations(): ConsentPluginDeclaration
	{
		return new ConsentPluginDeclaration(
			pluginSlug: 'iikiti-spam-akismet',
			services: [
				new ServiceDeclaration(
					serviceKey: 'akismet',
					name: 'Akismet Anti-Spam',
					category: ConsentCategory::NECESSARY,
					domains: ['rest.akismet.com'],
					privacyPolicyUrl: 'https://automattic.com/privacy/',
				),
			],
		);
	}
}
