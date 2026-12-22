<?php

declare(strict_types=1);

namespace iikiti\Extension\PopupsAndBanners\Admin;

use iikiti\CMS\Admin\AdminExtensionInterface;
use iikiti\CMS\Admin\AdminExtensionTrait;
use iikiti\CMS\Admin\PluginOwnedAdminExtensionInterface;
use iikiti\CMS\ApiResource\AdminMenuItem;
use iikiti\CMS\ApiResource\AdminScreen;
use iikiti\Extension\PopupsAndBanners\PopupsAndBannersBundle;

final class PopupsAdminExtension implements AdminExtensionInterface, PluginOwnedAdminExtensionInterface
{
	use AdminExtensionTrait;

	public function getPluginSlug(): string
	{
		return PopupsAndBannersBundle::PLUGIN_SLUG;
	}

	public function getMenuItems(): array
	{
		return [
			AdminMenuItem::create(
				'Popups & Banners',
				'/popups',
				'megaphone',
				69,
				[],
				'ROLE_SITE_MANAGER',
			),
		];
	}

	public function getAdminScreens(): array
	{
		return [
			new AdminScreen(
				path: '/popups',
				title: 'Popups & Banners',
				type: 'custom',
				component: 'PopupsDashboard',
				permission: 'ROLE_SITE_MANAGER',
				description: 'Block-editor-authored announcement bars, slide-ins, and conversion modals.',
				bundle: '/admin-plugins/iikiti-popups-and-banners/dist/admin.js',
			),
		];
	}

	public function getResources(): array
	{
		return [];
	}
}
