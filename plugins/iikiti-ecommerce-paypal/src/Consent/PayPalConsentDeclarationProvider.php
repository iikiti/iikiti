<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommercePayPal\Consent;

use iikiti\CMS\Consent\ConsentDeclarationProviderInterface;
use iikiti\CMS\Consent\ConsentPluginDeclaration;
use iikiti\Extension\EcommercePayPal\EcommercePayPalBundle;

final readonly class PayPalConsentDeclarationProvider implements ConsentDeclarationProviderInterface
{
	#[\Override]
	public function getPluginSlug(): string
	{
		return EcommercePayPalBundle::PLUGIN_SLUG;
	}

	#[\Override]
	public function getConsentDeclarations(): ConsentPluginDeclaration
	{
		return new ConsentPluginDeclaration(pluginSlug: EcommercePayPalBundle::PLUGIN_SLUG);
	}
}
