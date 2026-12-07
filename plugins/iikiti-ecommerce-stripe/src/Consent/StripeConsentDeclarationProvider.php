<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceStripe\Consent;

use iikiti\CMS\Consent\ConsentDeclarationProviderInterface;
use iikiti\CMS\Consent\ConsentPluginDeclaration;
use iikiti\Extension\EcommerceStripe\EcommerceStripeBundle;

final readonly class StripeConsentDeclarationProvider implements ConsentDeclarationProviderInterface
{
	#[\Override]
	public function getPluginSlug(): string
	{
		return EcommerceStripeBundle::PLUGIN_SLUG;
	}

	#[\Override]
	public function getConsentDeclarations(): ConsentPluginDeclaration
	{
		return new ConsentPluginDeclaration(
			pluginSlug: EcommerceStripeBundle::PLUGIN_SLUG,
		);
	}
}
