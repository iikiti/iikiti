<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceAdyen\Consent;

use iikiti\CMS\Consent\ConsentDeclarationProviderInterface;
use iikiti\CMS\Consent\ConsentPluginDeclaration;
use iikiti\Extension\EcommerceAdyen\EcommerceAdyenBundle;

final readonly class AdyenConsentDeclarationProvider implements ConsentDeclarationProviderInterface
{
	#[\Override]
	public function getPluginSlug(): string
	{
		return EcommerceAdyenBundle::PLUGIN_SLUG;
	}

	#[\Override]
	public function getConsentDeclarations(): ConsentPluginDeclaration
	{
		return new ConsentPluginDeclaration(pluginSlug: EcommerceAdyenBundle::PLUGIN_SLUG);
	}
}
