<?php

declare(strict_types=1);

namespace iikiti\Extension\Pwa\Consent;

use iikiti\CMS\Consent\ConsentCategory;
use iikiti\CMS\Consent\ConsentDeclarationProviderInterface;
use iikiti\CMS\Consent\ConsentPluginDeclaration;
use iikiti\CMS\Consent\ServiceDeclaration;
use iikiti\CMS\Consent\StorageKeyDeclaration;
use iikiti\Extension\Pwa\Settings\PwaSettingsSchemaProvider;

final readonly class PwaConsentDeclarationProvider implements ConsentDeclarationProviderInterface
{
	public const string SERVICE_OFFLINE = 'pwa_offline_functional';
	public const string INSTALL_STATE_STORAGE_KEY = 'iikiti_pwa_install_state';

	#[\Override]
	public function getPluginSlug(): string
	{
		return PwaSettingsSchemaProvider::PLUGIN_SLUG;
	}

	#[\Override]
	public function getConsentDeclarations(): ConsentPluginDeclaration
	{
		return new ConsentPluginDeclaration(
			pluginSlug: PwaSettingsSchemaProvider::PLUGIN_SLUG,
			services: [
				new ServiceDeclaration(
					serviceKey: self::SERVICE_OFFLINE,
					name: 'PWA Offline Caching & Install Prompt',
					category: ConsentCategory::FUNCTIONAL,
				),
			],
			storageKeys: [
				new StorageKeyDeclaration(
					storage: 'localStorage',
					keyPattern: self::INSTALL_STATE_STORAGE_KEY,
					category: ConsentCategory::FUNCTIONAL,
					purpose: 'Remembers whether the visitor dismissed or accepted the PWA install prompt.',
				),
				new StorageKeyDeclaration(
					storage: 'cacheStorage',
					keyPattern: 'iikiti-pwa-*',
					category: ConsentCategory::FUNCTIONAL,
					purpose: 'Stores public pages, assets, and the offline fallback page for offline reading.',
				),
			],
		);
	}
}
