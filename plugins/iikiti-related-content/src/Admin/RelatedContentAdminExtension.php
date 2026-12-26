<?php

declare(strict_types=1);

namespace iikiti\Extension\RelatedContent\Admin;

use iikiti\CMS\Admin\AdminExtensionInterface;
use iikiti\CMS\Admin\AdminExtensionTrait;
use iikiti\CMS\Admin\PluginOwnedAdminExtensionInterface;
use iikiti\CMS\ApiResource\AdminMenuItem;
use iikiti\CMS\ApiResource\AdminScreen;
use iikiti\Extension\RelatedContent\RelatedContentBundle;

final class RelatedContentAdminExtension implements AdminExtensionInterface, PluginOwnedAdminExtensionInterface
{
	use AdminExtensionTrait;

	public function getPluginSlug(): string
	{
		return RelatedContentBundle::PLUGIN_SLUG;
	}

	public function getMenuItems(): array
	{
		return [
			AdminMenuItem::create(
				'Related Content',
				'/related-content',
				'link',
				31,
				[],
				'ROLE_ADMIN',
			),
		];
	}

	public function getAdminScreens(): array
	{
		return [
			new AdminScreen(
				path: '/related-content',
				title: 'Related Content',
				type: 'custom',
				component: 'RelatedContent',
				permission: 'ROLE_ADMIN',
				description: 'Manage curated related items, directional goes-with links, category complement rules, and AI suggestion approvals.',
				bundle: '/admin-plugins/iikiti-related-content/dist/admin.js',
			),
		];
	}

	public function getResources(): array
	{
		return [];
	}
}
