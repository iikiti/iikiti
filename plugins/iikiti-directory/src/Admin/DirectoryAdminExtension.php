<?php

declare(strict_types=1);

namespace iikiti\Extension\Directory\Admin;

use iikiti\CMS\Admin\AdminExtensionInterface;
use iikiti\CMS\Admin\AdminExtensionTrait;
use iikiti\CMS\Admin\PluginOwnedAdminExtensionInterface;
use iikiti\CMS\ApiResource\AdminMenuItem;
use iikiti\CMS\ApiResource\AdminScreen;
use iikiti\Extension\Directory\DirectoryBundle;

final class DirectoryAdminExtension implements AdminExtensionInterface, PluginOwnedAdminExtensionInterface
{
	use AdminExtensionTrait;

	#[\Override]
	public function getPluginSlug(): string
	{
		return DirectoryBundle::PLUGIN_SLUG;
	}

	#[\Override]
	public function getMenuItems(): array
	{
		return [
			AdminMenuItem::create(
				'Directory',
				'/directory',
				'layout-grid',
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
				path: '/directory',
				title: 'Directory Builder & Content Intake',
				type: 'custom',
				component: 'DirectoryManager',
				permission: 'ROLE_EDITOR',
				description: 'Configure faceted directories, Form-to-Content intake profiles, staged-edit moderation queue, and signed owner-edit tokens.',
				bundle: '/admin-plugins/iikiti-directory/dist/admin.js',
			),
		];
	}

	#[\Override]
	public function getResources(): array
	{
		return [];
	}
}
