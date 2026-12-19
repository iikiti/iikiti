<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCore\Admin;

use iikiti\CMS\Admin\AdminExtensionInterface;
use iikiti\CMS\Admin\AdminExtensionTrait;
use iikiti\CMS\Admin\PluginOwnedAdminExtensionInterface;
use iikiti\CMS\ApiResource\AdminMenuItem;
use iikiti\CMS\ApiResource\AdminScreen;
use iikiti\Extension\EcommerceCore\EcommerceCoreBundle;

final class EcommerceCoreAdminExtension implements AdminExtensionInterface, PluginOwnedAdminExtensionInterface
{
	use AdminExtensionTrait;

	#[\Override]
	public function getPluginSlug(): string
	{
		return EcommerceCoreBundle::PLUGIN_SLUG;
	}

	#[\Override]
	public function getResources(): array
	{
		return [];
	}

	#[\Override]
	public function getMenuItems(): array
	{
		return [
			AdminMenuItem::create(
				label: 'Store Settings',
				path: '/ecommerce/settings',
				icon: 'settings',
				priority: 56,
				permission: 'ROLE_ECOMMERCE_MANAGER',
			),
		];
	}

	#[\Override]
	public function getAdminScreens(): array
	{
		return [
			new AdminScreen(
				path: '/ecommerce/settings',
				title: 'Store Settings & Hours',
				type: 'custom',
				component: 'StoreSettingsPage',
				permission: 'ROLE_ECOMMERCE_MANAGER',
				bundle: '/admin-plugins/iikiti-ecommerce-core/dist/admin.js',
			),
		];
	}
}
