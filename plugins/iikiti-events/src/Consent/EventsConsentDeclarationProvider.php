<?php

declare(strict_types=1);

namespace iikiti\Extension\Events\Consent;

use iikiti\CMS\Consent\ConsentCategory;
use iikiti\CMS\Consent\ConsentDeclarationProviderInterface;
use iikiti\CMS\Consent\ConsentPluginDeclaration;
use iikiti\CMS\Consent\CookieDeclaration;
use iikiti\Extension\Events\EventsBundle;

final readonly class EventsConsentDeclarationProvider implements ConsentDeclarationProviderInterface
{
	public function getPluginSlug(): string
	{
		return EventsBundle::PLUGIN_SLUG;
	}

	public function getConsentDeclarations(): ConsentPluginDeclaration
	{
		return new ConsentPluginDeclaration(
			pluginSlug: EventsBundle::PLUGIN_SLUG,
			cookies: [
				new CookieDeclaration(
					namePattern: 'iikiti_cart',
					category: ConsentCategory::NECESSARY,
					purpose: 'Maintains anonymous shopping cart session for paid event tickets and bookings.',
					duration: '14 days',
				),
			],
		);
	}
}
