<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceWishlists\Consent;

use iikiti\CMS\Consent\ConsentCategory;
use iikiti\CMS\Consent\ConsentDeclarationProviderInterface;
use iikiti\CMS\Consent\ConsentPluginDeclaration;
use iikiti\CMS\Consent\CookieDeclaration;
use iikiti\Extension\EcommerceWishlists\EcommerceWishlistsBundle;

final readonly class WishlistsConsentDeclarationProvider implements ConsentDeclarationProviderInterface
{
	#[\Override]
	public function getPluginSlug(): string
	{
		return EcommerceWishlistsBundle::PLUGIN_SLUG;
	}

	#[\Override]
	public function getConsentDeclarations(): ConsentPluginDeclaration
	{
		return new ConsentPluginDeclaration(
			pluginSlug: EcommerceWishlistsBundle::PLUGIN_SLUG,
			cookies: [
				new CookieDeclaration(
					namePattern: 'iikiti_wishlist',
					category: ConsentCategory::FUNCTIONAL,
					purpose: 'Persists guest wishlist across sessions',
					duration: '30 days',
					httpOnly: true,
					sameSite: 'Lax',
				),
			],
		);
	}
}
