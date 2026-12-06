<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCore\Consent;

use iikiti\CMS\Consent\ConsentDeclarationProviderInterface;
use iikiti\CMS\Consent\ConsentPluginDeclaration;
use iikiti\Extension\EcommerceCore\EcommerceCoreBundle;

final readonly class EcommerceConsentDeclarationProvider implements ConsentDeclarationProviderInterface
{
	#[\Override]
	public function getPluginSlug(): string
	{
		return EcommerceCoreBundle::PLUGIN_SLUG;
	}

	#[\Override]
	public function getConsentDeclarations(): ConsentPluginDeclaration
	{
		return new ConsentPluginDeclaration(
			pluginSlug: EcommerceCoreBundle::PLUGIN_SLUG,
		);
	}
}
