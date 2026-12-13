<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceAbandonedCart\Consent;

use iikiti\CMS\Consent\ConsentDeclarationProviderInterface;
use iikiti\CMS\Consent\ConsentPluginDeclaration;
use iikiti\Extension\EcommerceAbandonedCart\EcommerceAbandonedCartBundle;

final readonly class AbandonedCartConsentDeclarationProvider implements ConsentDeclarationProviderInterface
{
	#[\Override]
	public function getPluginSlug(): string
	{
		return EcommerceAbandonedCartBundle::PLUGIN_SLUG;
	}

	#[\Override]
	public function getConsentDeclarations(): ConsentPluginDeclaration
	{
		return new ConsentPluginDeclaration(pluginSlug: EcommerceAbandonedCartBundle::PLUGIN_SLUG);
	}
}
