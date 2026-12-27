<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceLoyalty\Admin;

use iikiti\CMS\Admin\AdminExtensionInterface;
use iikiti\CMS\Admin\AdminExtensionTrait;
use iikiti\CMS\Admin\PluginOwnedAdminExtensionInterface;
use iikiti\CMS\ApiResource\AdminMenuItem;
use iikiti\CMS\ApiResource\AdminScreen;
use iikiti\Extension\EcommerceLoyalty\EcommerceLoyaltyBundle;

final class EcommerceLoyaltyAdminExtension implements AdminExtensionInterface, PluginOwnedAdminExtensionInterface
{
	use AdminExtensionTrait;

	#[\Override]
	public function getPluginSlug(): string
	{
		return EcommerceLoyaltyBundle::PLUGIN_SLUG;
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
				label: 'Loyalty & VIP Tiers',
				path: '/ecommerce/loyalty',
				icon: 'award',
				priority: 65,
				permission: 'ROLE_ECOMMERCE_MANAGER',
			),
		];
	}

	#[\Override]
	public function getAdminScreens(): array
	{
		return [
			new AdminScreen(
				path: '/ecommerce/loyalty',
				title: 'Loyalty, Points & VIP Tiers',
				type: 'custom',
				component: 'LoyaltyPage',
				permission: 'ROLE_ECOMMERCE_MANAGER',
				bundle: '/admin-plugins/iikiti-ecommerce-loyalty/dist/admin.js',
			),
		];
	}
}
