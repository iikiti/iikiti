<?php

declare(strict_types=1);

namespace iikiti\Extension\SemanticSearch\Admin;

use iikiti\CMS\Admin\AdminExtensionInterface;
use iikiti\CMS\Admin\AdminExtensionTrait;
use iikiti\CMS\Admin\PluginOwnedAdminExtensionInterface;
use iikiti\CMS\ApiResource\AdminMenuItem;
use iikiti\CMS\ApiResource\AdminScreen;
use iikiti\Extension\SemanticSearch\Service\SemanticSearchConfig;

final class SemanticSearchAdminExtension implements AdminExtensionInterface, PluginOwnedAdminExtensionInterface
{
	use AdminExtensionTrait;

	public function getPluginSlug(): string
	{
		return SemanticSearchConfig::PLUGIN_SLUG;
	}

	public function getMenuItems(): array
	{
		return [
			AdminMenuItem::create(
				'Semantic Search',
				'/semantic-search',
				'sparkles',
				29,
				[],
				'ROLE_SUPER_ADMIN',
			),
		];
	}

	public function getAdminScreens(): array
	{
		return [
			new AdminScreen(
				path: '/semantic-search',
				title: 'Semantic Search',
				type: 'custom',
				component: 'SemanticSearch',
				permission: 'ROLE_SUPER_ADMIN',
				description: 'Configure pgvector hybrid search, embedding providers, RRF ranking weights, and opt-in DAM image captioning.',
				bundle: '/admin-plugins/iikiti-semantic-search/dist/admin.js',
			),
		];
	}

	public function getResources(): array
	{
		return [];
	}
}
