<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentHealth\Admin;

use iikiti\CMS\Admin\AdminExtensionInterface;
use iikiti\CMS\Admin\AdminExtensionTrait;
use iikiti\CMS\Admin\PluginOwnedAdminExtensionInterface;
use iikiti\CMS\ApiResource\AdminMenuItem;
use iikiti\CMS\ApiResource\AdminScreen;
use iikiti\Extension\ContentHealth\Service\ContentHealthSettings;

final class ContentHealthAdminExtension implements AdminExtensionInterface, PluginOwnedAdminExtensionInterface
{
	use AdminExtensionTrait;

	#[\Override]
	public function getPluginSlug(): string
	{
		return ContentHealthSettings::PLUGIN_SLUG;
	}

	#[\Override]
	public function getMenuItems(): array
	{
		return [
			AdminMenuItem::create(
				'Content health',
				'/content-health',
				'shield-check',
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
				path: '/content-health',
				title: 'Content health',
				type: 'custom',
				component: 'ContentHealthManager',
				permission: 'ROLE_EDITOR',
				description: 'Broken-link scanner, content staleness review policies, passive same-domain 404 monitor, and WCAG 2.2 AA governance.',
				bundle: '/admin-plugins/iikiti-content-health/dist/admin.js',
			),
		];
	}

	#[\Override]
	public function getResources(): array
	{
		return [];
	}
}
