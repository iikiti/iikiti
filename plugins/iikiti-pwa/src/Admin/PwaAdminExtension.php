<?php

declare(strict_types=1);

namespace iikiti\Extension\Pwa\Admin;

use iikiti\CMS\Admin\AdminExtensionInterface;
use iikiti\CMS\Admin\AdminExtensionTrait;
use iikiti\CMS\Admin\PluginOwnedAdminExtensionInterface;
use iikiti\CMS\ApiResource\AdminMenuItem;
use iikiti\CMS\ApiResource\AdminScreen;
use iikiti\Extension\Pwa\Settings\PwaSettingsSchemaProvider;

final class PwaAdminExtension implements AdminExtensionInterface, PluginOwnedAdminExtensionInterface
{
	use AdminExtensionTrait;

	#[\Override]
	public function getPluginSlug(): string
	{
		return PwaSettingsSchemaProvider::PLUGIN_SLUG;
	}

	#[\Override]
	public function getMenuItems(): array
	{
		return [
			AdminMenuItem::create(
				label: 'PWA & Offline',
				path: '/pwa',
				icon: 'smartphone',
				priority: 70,
				permission: 'ROLE_SITE_MANAGER',
			),
		];
	}

	#[\Override]
	public function getResources(): array
	{
		return [];
	}

	#[\Override]
	public function getAdminScreens(): array
	{
		return [
			new AdminScreen(
				path: '/pwa',
				title: 'PWA & Offline Mode',
				type: 'custom',
				component: 'PwaHub',
				permission: 'ROLE_SITE_MANAGER',
				bundle: '/admin-plugins/iikiti-pwa/dist/admin.js',
			),
		];
	}
}
