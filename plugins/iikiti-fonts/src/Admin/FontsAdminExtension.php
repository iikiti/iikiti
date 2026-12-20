<?php

declare(strict_types=1);

namespace iikiti\Extension\Fonts\Admin;

use iikiti\CMS\Admin\AdminExtensionInterface;
use iikiti\CMS\Admin\AdminExtensionTrait;
use iikiti\CMS\Admin\PluginOwnedAdminExtensionInterface;
use iikiti\CMS\ApiResource\AdminMenuItem;
use iikiti\CMS\ApiResource\AdminScreen;
use iikiti\Extension\Fonts\Controller\FontAssetController;

final class FontsAdminExtension implements AdminExtensionInterface, PluginOwnedAdminExtensionInterface
{
	use AdminExtensionTrait;

	#[\Override]
	public function getPluginSlug(): string
	{
		return FontAssetController::PLUGIN_SLUG;
	}

	#[\Override]
	public function getMenuItems(): array
	{
		return [
			AdminMenuItem::create(
				'Fonts',
				'/fonts',
				'type',
				69,
				[],
				'ROLE_EDITOR',
			),
		];
	}

	#[\Override]
	public function getAdminScreens(): array
	{
		return [
			new AdminScreen(
				path: '/fonts',
				title: 'Web Fonts',
				type: 'custom',
				component: 'FontManager',
				permission: 'ROLE_EDITOR',
				description: 'Self-hosted GDPR-safe web font manager with WOFF2 ingestion, unicode-range/page-exact subsetting, and preload controls.',
				bundle: '/admin-plugins/iikiti-fonts/dist/admin.js',
			),
		];
	}

	#[\Override]
	public function getResources(): array
	{
		return [];
	}
}
