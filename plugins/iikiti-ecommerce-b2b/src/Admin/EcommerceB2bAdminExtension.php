<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceB2b\Admin;

use iikiti\CMS\Admin\AdminExtensionInterface;
use iikiti\CMS\Admin\AdminExtensionTrait;
use iikiti\CMS\Admin\PluginOwnedAdminExtensionInterface;
use iikiti\CMS\ApiResource\AdminMenuItem;
use iikiti\CMS\ApiResource\AdminScreen;
use iikiti\Extension\EcommerceB2b\EcommerceB2bBundle;

final class EcommerceB2bAdminExtension implements AdminExtensionInterface, PluginOwnedAdminExtensionInterface
{
	use AdminExtensionTrait;

	#[\Override]
	public function getPluginSlug(): string
	{
		return EcommerceB2bBundle::PLUGIN_SLUG;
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
				label: 'B2B & Wholesale',
				path: '/ecommerce/b2b',
				icon: 'building-2',
				priority: 57,
				permission: 'ROLE_ECOMMERCE_MANAGER',
			),
		];
	}

	#[\Override]
	public function getAdminScreens(): array
	{
		return [
			new AdminScreen(
				path: '/ecommerce/b2b',
				title: 'B2B Accounts, RFQs & Net Terms',
				type: 'custom',
				component: 'B2bAdminPage',
				permission: 'ROLE_ECOMMERCE_MANAGER',
				bundle: '/admin-plugins/iikiti-ecommerce-b2b/dist/admin.js',
			),
		];
	}
}
