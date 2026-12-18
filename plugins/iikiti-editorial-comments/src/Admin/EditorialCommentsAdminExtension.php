<?php

declare(strict_types=1);

namespace iikiti\Extension\EditorialComments\Admin;

use iikiti\CMS\Admin\AdminExtensionInterface;
use iikiti\CMS\Admin\AdminExtensionTrait;
use iikiti\CMS\Admin\PluginOwnedAdminExtensionInterface;
use iikiti\CMS\ApiResource\AdminMenuItem;
use iikiti\CMS\ApiResource\AdminScreen;
use iikiti\Extension\EditorialComments\EditorialCommentsBundle;

final class EditorialCommentsAdminExtension implements AdminExtensionInterface, PluginOwnedAdminExtensionInterface
{
	use AdminExtensionTrait;

	#[\Override]
	public function getPluginSlug(): string
	{
		return EditorialCommentsBundle::PLUGIN_SLUG;
	}

	#[\Override]
	public function getMenuItems(): array
	{
		return [
			AdminMenuItem::create(
				'Editorial comments',
				'/editorial-comments',
				'message-square',
				68,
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
				path: '/editorial-comments',
				title: 'Editorial comments',
				type: 'custom',
				component: 'EditorialCommentsSettings',
				permission: 'ROLE_SITE_MANAGER',
				description: 'Configure inline editorial review thread policies, @mention email alerts, and Workflow Task Inbox sync.',
				bundle: '/admin-plugins/iikiti-editorial-comments/dist/admin.js',
			),
		];
	}

	#[\Override]
	public function getResources(): array
	{
		return [];
	}
}
