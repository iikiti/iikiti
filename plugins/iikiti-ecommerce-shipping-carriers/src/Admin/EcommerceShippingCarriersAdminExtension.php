<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceShippingCarriers\Admin;

use iikiti\CMS\Admin\AdminExtensionInterface;
use iikiti\CMS\Admin\AdminExtensionTrait;
use iikiti\CMS\Admin\PluginOwnedAdminExtensionInterface;
use iikiti\CMS\ApiResource\AdminMenuItem;
use iikiti\CMS\ApiResource\AdminScreen;
use iikiti\Extension\EcommerceShippingCarriers\EcommerceShippingCarriersBundle;

final class EcommerceShippingCarriersAdminExtension implements AdminExtensionInterface, PluginOwnedAdminExtensionInterface
{
	use AdminExtensionTrait;

	#[\Override]
	public function getPluginSlug(): string
	{
		return EcommerceShippingCarriersBundle::PLUGIN_SLUG;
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
				label: 'Live Shipping Carriers',
				path: '/ecommerce/shipping-carriers',
				icon: 'truck',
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
				path: '/ecommerce/shipping-carriers',
				title: 'Live Shipping Carriers',
				type: 'custom',
				component: 'ShippingCarriersPage',
				permission: 'ROLE_ECOMMERCE_MANAGER',
				bundle: '/admin-plugins/iikiti-ecommerce-shipping-carriers/dist/admin.js',
			),
		];
	}
}
