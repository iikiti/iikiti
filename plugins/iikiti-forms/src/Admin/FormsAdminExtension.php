<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Admin;

use iikiti\CMS\Admin\AdminExtensionInterface;
use iikiti\CMS\Admin\AdminExtensionTrait;
use iikiti\CMS\Admin\PluginOwnedAdminExtensionInterface;
use iikiti\CMS\ApiResource\AdminMenuItem;
use iikiti\CMS\ApiResource\AdminScreen;

final class FormsAdminExtension implements AdminExtensionInterface, PluginOwnedAdminExtensionInterface
{
	use AdminExtensionTrait;

	#[\Override]
	public function getPluginSlug(): string
	{
		return 'iikiti-forms';
	}

	#[\Override]
	public function getMenuItems(): array
	{
		return [
			AdminMenuItem::create('Forms', '/forms', 'inbox', 68, [], 'ROLE_EDITOR'),
		];
	}

	#[\Override]
	public function getAdminScreens(): array
	{
		return [
			new AdminScreen(
				path: '/forms',
				title: 'Forms & Submissions Inbox',
				type: 'custom',
				component: 'FormsManager',
				permission: 'ROLE_EDITOR',
				description: 'Manage forms, schema-only fields, submissions inbox, notifications, webhooks, integrations, and retention.',
				bundle: '/admin-plugins/iikiti-forms/dist/admin.js',
			),
		];
	}

	#[\Override]
	public function getResources(): array
	{
		return [];
	}
}
