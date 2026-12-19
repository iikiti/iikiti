<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceBopis\Admin;

use iikiti\CMS\Admin\AdminExtensionInterface;
use iikiti\CMS\Admin\AdminExtensionTrait;
use iikiti\CMS\Admin\PluginOwnedAdminExtensionInterface;
use iikiti\CMS\ApiResource\AdminMenuItem;
use iikiti\CMS\ApiResource\AdminScreen;
use iikiti\Extension\EcommerceBopis\EcommerceBopisBundle;

final class EcommerceBopisAdminExtension implements AdminExtensionInterface, PluginOwnedAdminExtensionInterface
{
	use AdminExtensionTrait;

	#[\Override]
	public function getPluginSlug(): string
	{
		return EcommerceBopisBundle::PLUGIN_SLUG;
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
				label: 'BOPIS & Pickup',
				path: '/ecommerce/bopis',
				icon: 'store',
				priority: 58,
				permission: 'ROLE_ECOMMERCE_FULFILLMENT',
			),
			AdminMenuItem::create(
				label: 'Tablet POS',
				path: '/ecommerce/pos',
				icon: 'credit-card',
				priority: 59,
				permission: 'ROLE_ECOMMERCE_FULFILLMENT',
			),
		];
	}

	#[\Override]
	public function getAdminScreens(): array
	{
		return [
			new AdminScreen(
				path: '/ecommerce/bopis',
				title: 'BOPIS & Click-and-Collect',
				type: 'custom',
				component: 'BopisAdminPage',
				permission: 'ROLE_ECOMMERCE_FULFILLMENT',
				bundle: '/admin-plugins/iikiti-ecommerce-bopis/dist/admin.js',
			),
			new AdminScreen(
				path: '/ecommerce/pos',
				title: 'Tablet POS',
				type: 'custom',
				component: 'TabletPosPage',
				permission: 'ROLE_ECOMMERCE_FULFILLMENT',
				bundle: '/admin-plugins/iikiti-ecommerce-bopis/dist/pos.js',
			),
		];
	}
}
