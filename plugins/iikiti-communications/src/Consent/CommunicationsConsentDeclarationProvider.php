<?php

declare(strict_types=1);

namespace iikiti\Extension\Communications\Consent;

use iikiti\CMS\Consent\ConsentCategory;
use iikiti\CMS\Consent\ConsentDeclarationProviderInterface;
use iikiti\CMS\Consent\ConsentPluginDeclaration;
use iikiti\CMS\Consent\ServiceDeclaration;
use iikiti\Extension\Communications\Mail\HubEmailSender;

final readonly class CommunicationsConsentDeclarationProvider implements ConsentDeclarationProviderInterface
{
	public function getPluginSlug(): string
	{
		return HubEmailSender::PLUGIN_SLUG;
	}

	public function getConsentDeclarations(): ConsentPluginDeclaration
	{
		return new ConsentPluginDeclaration(
			pluginSlug: HubEmailSender::PLUGIN_SLUG,
			services: [
				new ServiceDeclaration(
					serviceKey: 'communications_tracking',
					name: 'Email Open & Click Tracking',
					category: ConsentCategory::MARKETING,
				),
			],
		);
	}
}
