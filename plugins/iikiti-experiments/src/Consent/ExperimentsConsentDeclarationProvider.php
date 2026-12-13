<?php

declare(strict_types=1);

namespace iikiti\Extension\Experiments\Consent;

use iikiti\CMS\Consent\ConsentCategory;
use iikiti\CMS\Consent\ConsentDeclarationProviderInterface;
use iikiti\CMS\Consent\ConsentPluginDeclaration;
use iikiti\CMS\Consent\CookieDeclaration;
use iikiti\CMS\Consent\StorageKeyDeclaration;
use iikiti\Extension\Experiments\ExperimentsBundle;

final readonly class ExperimentsConsentDeclarationProvider implements ConsentDeclarationProviderInterface
{
	public const string VISITOR_COOKIE_NAME = 'iikiti_exp_id';

	public function getPluginSlug(): string
	{
		return ExperimentsBundle::PLUGIN_SLUG;
	}

	public function getConsentDeclarations(): ConsentPluginDeclaration
	{
		return new ConsentPluginDeclaration(
			pluginSlug: ExperimentsBundle::PLUGIN_SLUG,
			cookies: [
				new CookieDeclaration(
					namePattern: self::VISITOR_COOKIE_NAME,
					category: ConsentCategory::ANALYTICS,
					purpose: 'Sticky first-party A/B experiment variant assignment and multi-page conversion attribution (set only when analytics consent is granted)',
					maxAgeSeconds: 90 * 86400,
					serviceKey: ExperimentsBundle::PLUGIN_SLUG,
				),
			],
			storageKeys: [
				new StorageKeyDeclaration(
					storage: 'localStorage',
					keyPattern: 'iikiti:exp:*',
					category: ConsentCategory::ANALYTICS,
					purpose: 'Client-side mirror of consented experiment variant assignments for multi-page conversion attribution',
					serviceKey: ExperimentsBundle::PLUGIN_SLUG,
				),
			],
		);
	}
}
