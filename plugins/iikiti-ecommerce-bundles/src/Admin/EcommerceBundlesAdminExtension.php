<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceBundles\Admin;

use iikiti\CMS\Admin\AdminExtensionInterface;
use iikiti\CMS\Admin\AdminExtensionTrait;
use iikiti\CMS\Admin\PluginOwnedAdminExtensionInterface;
use iikiti\CMS\ApiResource\AdminMenuItem;
use iikiti\CMS\ApiResource\AdminScreen;
use iikiti\Extension\EcommerceBundles\EcommerceBundlesBundle;

final class EcommerceBundlesAdminExtension implements AdminExtensionInterface, PluginOwnedAdminExtensionInterface
{
	use AdminExtensionTrait;

	#[\Override]
	public function getPluginSlug(): string
	{
		return EcommerceBundlesBundle::PLUGIN_SLUG;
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
				label: 'Bundles & Upsells',
				path: '/ecommerce/bundles',
				icon: 'layers',
				priority: 61,
				permission: 'ROLE_ECOMMERCE_MANAGE',
			),
		];
	}

	#[\Override]
	public function getAdminScreens(): array
	{
		return [
			new AdminScreen(
				path: '/ecommerce/bundles',
				title: 'Bundles & Upsells',
				type: 'custom',
				component: 'BundlesPage',
				permission: 'ROLE_ECOMMERCE_MANAGE',
				bundle: '/admin-plugins/iikiti-ecommerce-bundles/dist/admin.js',
			),
		];
	}
}
