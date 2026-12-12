<?php

declare(strict_types=1);

namespace iikiti\Extension\DesignTokens\Admin;

use iikiti\CMS\Admin\AdminExtensionInterface;
use iikiti\CMS\Admin\AdminExtensionTrait;
use iikiti\CMS\Admin\PluginOwnedAdminExtensionInterface;
use iikiti\CMS\ApiResource\AdminMenuItem;
use iikiti\CMS\ApiResource\AdminScreen;
use iikiti\Extension\DesignTokens\Web\DesignTokensPageRenderContributor;

final class DesignTokensAdminExtension implements AdminExtensionInterface, PluginOwnedAdminExtensionInterface
{
	use AdminExtensionTrait;

	public const string PLUGIN_SLUG = DesignTokensPageRenderContributor::PLUGIN_SLUG;

	#[\Override]
	public function getPluginSlug(): string
	{
		return self::PLUGIN_SLUG;
	}

	#[\Override]
	public function getMenuItems(): array
	{
		return [
			AdminMenuItem::create(
				'Design Tokens',
				'/design-tokens',
				'palette',
				68,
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
				path: '/design-tokens',
				title: 'Design Token Studio',
				type: 'custom',
				component: 'DesignTokenStudio',
				permission: 'ROLE_EDITOR',
				description: 'Visual multi-brand design token studio with Site/SiteGroup inheritance, live WCAG contrast checks, and DAM WOFF2 webfonts.',
				bundle: '/admin-plugins/iikiti-design-tokens/dist/admin.js',
			),
		];
	}

	#[\Override]
	public function getResources(): array
	{
		return [];
	}
}
