<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceSquare\Consent;

use iikiti\CMS\Consent\ConsentDeclarationProviderInterface;
use iikiti\CMS\Consent\ConsentPluginDeclaration;
use iikiti\Extension\EcommerceSquare\EcommerceSquareBundle;

final readonly class SquareConsentDeclarationProvider implements ConsentDeclarationProviderInterface
{
	#[\Override]
	public function getPluginSlug(): string
	{
		return EcommerceSquareBundle::PLUGIN_SLUG;
	}

	#[\Override]
	public function getConsentDeclarations(): ConsentPluginDeclaration
	{
		return new ConsentPluginDeclaration(pluginSlug: EcommerceSquareBundle::PLUGIN_SLUG);
	}
}
