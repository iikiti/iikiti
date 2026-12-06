<?php

declare(strict_types=1);

namespace iikiti\Extension\Comments\Admin;

use iikiti\CMS\Admin\AdminExtensionTrait;
use iikiti\CMS\Admin\PluginOwnedAdminExtensionInterface;
use iikiti\CMS\ApiResource\AdminMenuItem;
use iikiti\CMS\ApiResource\AdminScreen;
use iikiti\Extension\Comments\CommentsBundle;

final class CommentsAdminExtension implements PluginOwnedAdminExtensionInterface
{
	use AdminExtensionTrait;

	#[\Override]
	public function getPluginSlug(): string
	{
		return CommentsBundle::PLUGIN_SLUG;
	}

	#[\Override]
	public function getResources(): array
	{
		return [];
	}

	#[\Override]
	public function getMenuItems(): array
	{
		return [
			AdminMenuItem::create(
				label: 'Comments',
				path: '/plugins/iikiti-comments/moderation',
				icon: 'message-square',
				priority: 320,
				children: [
					AdminMenuItem::create('Moderation Queue', '/plugins/iikiti-comments/moderation', 'shield-check', 30, permission: CommentsBundle::ROLE_COMMENT_MODERATOR),
					AdminMenuItem::create('Settings', '/plugins/iikiti-comments/settings', 'sliders-horizontal', 20, permission: 'ROLE_SITE_MANAGER'),
					AdminMenuItem::create('Notifications & Integrations', '/plugins/iikiti-comments/outbound', 'bell', 10, permission: 'ROLE_SITE_MANAGER'),
				],
				permission: CommentsBundle::ROLE_COMMENT_MODERATOR,
			),
		];
	}

	#[\Override]
	public function getAdminScreens(): array
	{
		$bundle = '/admin-plugins/iikiti-comments/dist/admin.js';

		return [
			new AdminScreen(
				path: '/plugins/iikiti-comments/moderation',
				title: 'Comment Moderation',
				type: 'custom',
				bundle: $bundle,
				component: 'CommentsModerationPage',
				icon: 'shield-check',
			),
			new AdminScreen(
				path: '/plugins/iikiti-comments/settings',
				title: 'Comment Settings',
				type: 'custom',
				bundle: $bundle,
				component: 'CommentsSettingsPage',
				icon: 'sliders-horizontal',
			),
			new AdminScreen(
				path: '/plugins/iikiti-comments/outbound',
				title: 'Comment Notifications & Integrations',
				type: 'custom',
				bundle: $bundle,
				component: 'CommentsOutboundPage',
				icon: 'bell',
			),
		];
	}
}
