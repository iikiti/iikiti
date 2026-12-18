<?php

declare(strict_types=1);

namespace iikiti\Extension\Importers\Admin;

use iikiti\CMS\Admin\AdminExtensionInterface;
use iikiti\CMS\Admin\AdminExtensionTrait;
use iikiti\CMS\Admin\PluginOwnedAdminExtensionInterface;
use iikiti\CMS\ApiResource\AdminMenuItem;
use iikiti\CMS\ApiResource\AdminScreen;
use iikiti\Extension\Importers\ImportersBundle;

final class ImportersAdminExtension implements AdminExtensionInterface, PluginOwnedAdminExtensionInterface
{
	use AdminExtensionTrait;

	#[\Override]
	public function getPluginSlug(): string
	{
		return ImportersBundle::PLUGIN_SLUG;
	}

	#[\Override]
	public function getMenuItems(): array
	{
		return [
			AdminMenuItem::create(
				'Migration Importers',
				'/importers',
				'upload-cloud',
				74,
				[],
				'ROLE_SITE_MANAGER',
			),
		];
	}

	#[\Override]
	public function getAdminScreens(): array
	{
		return [
			new AdminScreen(
				path: '/importers',
				title: 'Migration Importers',
				type: 'custom',
				component: 'ImportersAdmin',
				permission: 'ROLE_SITE_MANAGER',
				description: 'Import content from WordPress WXR, Drupal JSON:API/JSON, Markdown, or CSV with dry-run preview, DAM ingestion, and 301 redirects.',
				bundle: '/admin-plugins/iikiti-importers/dist/admin.js',
			),
		];
	}

	#[\Override]
	public function getResources(): array
	{
		return [];
	}
}
