<?php

declare(strict_types=1);

namespace iikiti\Extension\SsoOidc\Admin;

use iikiti\CMS\Admin\AdminExtensionInterface;
use iikiti\CMS\Admin\AdminExtensionTrait;
use iikiti\CMS\Admin\PluginOwnedAdminExtensionInterface;
use iikiti\CMS\ApiResource\AdminMenuItem;
use iikiti\CMS\ApiResource\AdminScreen;
use iikiti\Extension\SsoOidc\SsoOidcBundle;

final class SsoAdminExtension implements AdminExtensionInterface, PluginOwnedAdminExtensionInterface
{
	use AdminExtensionTrait;

	#[\Override]
	public function getPluginSlug(): string
	{
		return SsoOidcBundle::PLUGIN_SLUG;
	}

	#[\Override]
	public function getMenuItems(): array
	{
		return [
			AdminMenuItem::create(
				'Enterprise SSO',
				'/security/sso',
				'shield-check',
				73,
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
				path: '/security/sso',
				title: 'Enterprise SSO (OIDC & SAML 2.0)',
				type: 'custom',
				component: 'SsoProvidersManager',
				permission: 'ROLE_SITE_MANAGER',
				description: 'Configure OIDC and SAML 2.0 identity providers, JIT provisioning, and group-to-role mapping.',
				bundle: '/admin-plugins/iikiti-sso-oidc/dist/admin.js',
			),
		];
	}

	#[\Override]
	public function getResources(): array
	{
		return [];
	}
}
