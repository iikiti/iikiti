<?php

declare(strict_types=1);

namespace iikiti\Extension\Experiments\Admin;

use iikiti\CMS\Admin\AdminExtensionInterface;
use iikiti\CMS\Admin\AdminExtensionTrait;
use iikiti\CMS\Admin\PluginOwnedAdminExtensionInterface;
use iikiti\CMS\ApiResource\AdminMenuItem;
use iikiti\CMS\ApiResource\AdminScreen;
use iikiti\Extension\Experiments\ExperimentsBundle;

final class ExperimentsAdminExtension implements AdminExtensionInterface, PluginOwnedAdminExtensionInterface
{
	use AdminExtensionTrait;

	public function getPluginSlug(): string
	{
		return ExperimentsBundle::PLUGIN_SLUG;
	}

	public function getMenuItems(): array
	{
		return [
			AdminMenuItem::create(
				'Experiments',
				'/experiments',
				'flask-conical',
				68,
				[],
				'ROLE_SITE_MANAGER',
			),
		];
	}

	public function getAdminScreens(): array
	{
		return [
			new AdminScreen(
				path: '/experiments',
				title: 'Experiments',
				type: 'custom',
				component: 'ExperimentsDashboard',
				permission: 'ROLE_SITE_MANAGER',
				description: 'Privacy-safe A/B testing and edge-compatible personalization.',
				bundle: '/admin-plugins/iikiti-experiments/dist/admin.js',
			),
		];
	}

	public function getResources(): array
	{
		return [];
	}
}
