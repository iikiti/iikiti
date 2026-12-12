<?php

declare(strict_types=1);

namespace iikiti\Extension\Feeds\Admin;

use iikiti\CMS\Admin\AdminExtensionInterface;
use iikiti\CMS\Admin\AdminExtensionTrait;
use iikiti\CMS\Admin\PluginOwnedAdminExtensionInterface;
use iikiti\CMS\ApiResource\AdminMenuItem;
use iikiti\CMS\ApiResource\AdminScreen;
use iikiti\Extension\Feeds\Web\FeedsPageRenderContributor;

final class FeedsAdminExtension implements AdminExtensionInterface, PluginOwnedAdminExtensionInterface
{
	use AdminExtensionTrait;

	#[\Override]
	public function getPluginSlug(): string
	{
		return FeedsPageRenderContributor::PLUGIN_SLUG;
	}

	#[\Override]
	public function getMenuItems(): array
	{
		return [
			AdminMenuItem::create('RSS & Podcast Feeds', '/feeds', 'rss', 67, [], 'ROLE_EDITOR'),
		];
	}

	#[\Override]
	public function getAdminScreens(): array
	{
		return [
			new AdminScreen(
				path: '/feeds',
				title: 'RSS & Podcast Feeds',
				type: 'custom',
				component: 'FeedsManager',
				permission: 'ROLE_EDITOR',
				description: 'Manage RSS 2.0, Atom 1.0, and Apple Podcasts / Podcasting 2.0 feeds.',
				bundle: '/admin-plugins/iikiti-feeds/dist/admin.js',
			),
		];
	}

	#[\Override]
	public function getResources(): array
	{
		return [];
	}
}
