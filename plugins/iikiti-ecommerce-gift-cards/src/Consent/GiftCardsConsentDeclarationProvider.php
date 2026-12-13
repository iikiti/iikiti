<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceGiftCards\Consent;

use iikiti\CMS\Consent\ConsentDeclarationProviderInterface;
use iikiti\CMS\Consent\ConsentPluginDeclaration;
use iikiti\Extension\EcommerceGiftCards\EcommerceGiftCardsBundle;

final readonly class GiftCardsConsentDeclarationProvider implements ConsentDeclarationProviderInterface
{
	#[\Override]
	public function getPluginSlug(): string
	{
		return EcommerceGiftCardsBundle::PLUGIN_SLUG;
	}

	#[\Override]
	public function getConsentDeclarations(): ConsentPluginDeclaration
	{
		return new ConsentPluginDeclaration(pluginSlug: EcommerceGiftCardsBundle::PLUGIN_SLUG);
	}
}
