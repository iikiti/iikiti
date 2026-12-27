<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceLoyalty\Consent;

use iikiti\CMS\Consent\ConsentDeclarationProviderInterface;
use iikiti\CMS\Consent\ConsentPluginDeclaration;
use iikiti\Extension\EcommerceLoyalty\EcommerceLoyaltyBundle;

final readonly class LoyaltyConsentDeclarationProvider implements ConsentDeclarationProviderInterface
{
	#[\Override]
	public function getPluginSlug(): string
	{
		return EcommerceLoyaltyBundle::PLUGIN_SLUG;
	}

	#[\Override]
	public function getConsentDeclarations(): ConsentPluginDeclaration
	{
		return new ConsentPluginDeclaration(pluginSlug: EcommerceLoyaltyBundle::PLUGIN_SLUG);
	}
}
