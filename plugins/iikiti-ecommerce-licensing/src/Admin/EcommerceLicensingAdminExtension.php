<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceLicensing\Admin;

use iikiti\CMS\Admin\AdminExtensionInterface;
use iikiti\CMS\Admin\AdminExtensionTrait;
use iikiti\CMS\Admin\PluginOwnedAdminExtensionInterface;
use iikiti\CMS\ApiResource\AdminMenuItem;
use iikiti\CMS\ApiResource\AdminScreen;
use iikiti\Extension\EcommerceLicensing\EcommerceLicensingBundle;

final class EcommerceLicensingAdminExtension implements AdminExtensionInterface, PluginOwnedAdminExtensionInterface
{
	use AdminExtensionTrait;

	#[\Override]
	public function getPluginSlug(): string
	{
		return EcommerceLicensingBundle::PLUGIN_SLUG;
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
				label: 'Software Licenses',
				path: '/ecommerce/licenses',
				icon: 'key',
				priority: 60,
				permission: 'ROLE_ECOMMERCE_SUPPORT',
			),
		];
	}

	#[\Override]
	public function getAdminScreens(): array
	{
		return [
			new AdminScreen(
				path: '/ecommerce/licenses',
				title: 'Software Licenses',
				type: 'custom',
				component: 'LicensesPage',
				permission: 'ROLE_ECOMMERCE_SUPPORT',
				bundle: '/admin-plugins/iikiti-ecommerce-licensing/dist/admin.js',
			),
		];
	}
}
