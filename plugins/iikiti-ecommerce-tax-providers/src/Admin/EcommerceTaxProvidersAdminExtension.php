<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceTaxProviders\Admin;

use iikiti\CMS\Admin\AdminExtensionInterface;
use iikiti\CMS\Admin\AdminExtensionTrait;
use iikiti\CMS\Admin\PluginOwnedAdminExtensionInterface;
use iikiti\CMS\ApiResource\AdminMenuItem;
use iikiti\CMS\ApiResource\AdminScreen;
use iikiti\Extension\EcommerceTaxProviders\EcommerceTaxProvidersBundle;

final class EcommerceTaxProvidersAdminExtension implements AdminExtensionInterface, PluginOwnedAdminExtensionInterface
{
	use AdminExtensionTrait;

	#[\Override]
	public function getPluginSlug(): string
	{
		return EcommerceTaxProvidersBundle::PLUGIN_SLUG;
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
				label: 'Live Tax Providers',
				path: '/ecommerce/tax-providers',
				icon: 'receipt',
				priority: 55,
				permission: 'ROLE_ECOMMERCE_MANAGER',
			),
		];
	}

	#[\Override]
	public function getAdminScreens(): array
	{
		return [
			new AdminScreen(
				path: '/ecommerce/tax-providers',
				title: 'Live Tax Providers & VAT',
				type: 'custom',
				component: 'TaxProvidersPage',
				permission: 'ROLE_ECOMMERCE_MANAGER',
				bundle: '/admin-plugins/iikiti-ecommerce-tax-providers/dist/admin.js',
			),
		];
	}
}
