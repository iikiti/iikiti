<?php

declare(strict_types=1);

namespace iikiti\Extension\GeoRouting\Consent;

use iikiti\CMS\Consent\ConsentCategory;
use iikiti\CMS\Consent\ConsentDeclarationProviderInterface;
use iikiti\CMS\Consent\ConsentPluginDeclaration;
use iikiti\CMS\Consent\StorageKeyDeclaration;
use iikiti\Extension\GeoRouting\GeoRoutingBundle;

final readonly class GeoRoutingConsentDeclarationProvider implements ConsentDeclarationProviderInterface
{
	public const string DISMISS_STORAGE_KEY = 'iikiti_geo_suggestion_dismissed';

	public function getPluginSlug(): string
	{
		return GeoRoutingBundle::PLUGIN_SLUG;
	}

	public function getConsentDeclarations(): ConsentPluginDeclaration
	{
		return new ConsentPluginDeclaration(
			pluginSlug: GeoRoutingBundle::PLUGIN_SLUG,
			cookies: [],
			storageKeys: [
				new StorageKeyDeclaration(
					storage: 'localStorage',
					keyPattern: self::DISMISS_STORAGE_KEY,
					category: ConsentCategory::FUNCTIONAL,
					purpose: 'Remembers when a visitor dismisses the region/currency/locale suggestion banner (fails closed to in-memory dismissal when functional consent is denied or GPC is active).',
					serviceKey: GeoRoutingBundle::PLUGIN_SLUG,
				),
			],
			services: [],
		);
	}
}
