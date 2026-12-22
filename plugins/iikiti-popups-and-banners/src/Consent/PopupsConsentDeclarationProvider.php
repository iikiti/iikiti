<?php

declare(strict_types=1);

namespace iikiti\Extension\PopupsAndBanners\Consent;

use iikiti\CMS\Consent\ConsentCategory;
use iikiti\CMS\Consent\ConsentDeclarationProviderInterface;
use iikiti\CMS\Consent\ConsentPluginDeclaration;
use iikiti\CMS\Consent\ServiceDeclaration;
use iikiti\CMS\Consent\StorageKeyDeclaration;
use iikiti\Extension\PopupsAndBanners\PopupsAndBannersBundle;

final readonly class PopupsConsentDeclarationProvider implements ConsentDeclarationProviderInterface
{
	public const string FREQUENCY_CAP_STORAGE_KEY = 'iikiti_popup_caps';
	public const string ANALYTICS_SERVICE_KEY = 'iikiti_popups_analytics';

	public function getPluginSlug(): string
	{
		return PopupsAndBannersBundle::PLUGIN_SLUG;
	}

	public function getConsentDeclarations(): ConsentPluginDeclaration
	{
		return new ConsentPluginDeclaration(
			pluginSlug: PopupsAndBannersBundle::PLUGIN_SLUG,
			cookies: [],
			storageKeys: [
				new StorageKeyDeclaration(
					storage: 'localStorage',
					keyPattern: self::FREQUENCY_CAP_STORAGE_KEY,
					category: ConsentCategory::FUNCTIONAL,
					purpose: 'Remembers popup/banner dismissal cooldowns and impression frequency caps across page views (fails closed to in-memory capping when functional consent is denied or GPC is active)',
					serviceKey: PopupsAndBannersBundle::PLUGIN_SLUG,
				),
			],
			services: [
				new ServiceDeclaration(
					serviceKey: self::ANALYTICS_SERVICE_KEY,
					name: 'Popups & Banners Conversion Analytics',
					category: ConsentCategory::ANALYTICS,
				),
			],
		);
	}
}
