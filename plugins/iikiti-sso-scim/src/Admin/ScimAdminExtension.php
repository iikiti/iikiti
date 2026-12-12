<?php

declare(strict_types=1);

namespace iikiti\Extension\SsoScim\Admin;

use iikiti\CMS\Admin\AdminExtensionInterface;
use iikiti\CMS\Admin\AdminExtensionTrait;
use iikiti\CMS\Admin\PluginOwnedAdminExtensionInterface;
use iikiti\CMS\ApiResource\AdminMenuItem;
use iikiti\CMS\ApiResource\AdminScreen;
use iikiti\Extension\SsoScim\SsoScimBundle;

final class ScimAdminExtension implements AdminExtensionInterface, PluginOwnedAdminExtensionInterface
{
	use AdminExtensionTrait;

	#[\Override]
	public function getPluginSlug(): string
	{
		return SsoScimBundle::PLUGIN_SLUG;
	}

	#[\Override]
	public function getMenuItems(): array
	{
		return [
			AdminMenuItem::create(
				'SCIM 2.0 Provisioning',
				'/security/scim',
				'users-cog',
				74,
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
				path: '/security/scim',
				title: 'SCIM 2.0 Provisioning',
				type: 'custom',
				component: 'ScimClientsManager',
				permission: 'ROLE_SITE_MANAGER',
				description: 'Manage SCIM 2.0 provisioning clients, bearer tokens, role and group mappings, and synced resources.',
				bundle: '/admin-plugins/iikiti-sso-scim/dist/admin.js',
			),
		];
	}

	#[\Override]
	public function getResources(): array
	{
		return [];
	}
}
