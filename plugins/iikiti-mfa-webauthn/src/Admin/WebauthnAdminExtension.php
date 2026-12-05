<?php

declare(strict_types=1);

namespace iikiti\Extension\MfaWebauthn\Admin;

use iikiti\CMS\Admin\AdminExtensionInterface;
use iikiti\CMS\Admin\AdminExtensionTrait;
use iikiti\CMS\Admin\PluginOwnedAdminExtensionInterface;
use iikiti\CMS\ApiResource\AdminMenuItem;
use iikiti\CMS\ApiResource\AdminScreen;
use iikiti\Extension\MfaWebauthn\MfaWebauthnBundle;

final class WebauthnAdminExtension implements AdminExtensionInterface, PluginOwnedAdminExtensionInterface
{
	use AdminExtensionTrait;

	#[\Override]
	public function getPluginSlug(): string
	{
		return MfaWebauthnBundle::PLUGIN_SLUG;
	}

	#[\Override]
	public function getMenuItems(): array
	{
		return [
			AdminMenuItem::create(
				'Passkeys',
				'/security/passkeys',
				'key-round',
				72,
				[],
				'ROLE_USER',
			),
		];
	}

	#[\Override]
	public function getAdminScreens(): array
	{
		return [
			new AdminScreen(
				path: '/security/passkeys',
				title: 'Passkeys & Security Keys',
				type: 'custom',
				component: 'PasskeysManager',
				permission: 'ROLE_USER',
				description: 'Register and manage WebAuthn passkeys and hardware security keys.',
				bundle: '/admin-plugins/iikiti-mfa-webauthn/dist/admin.js',
			),
		];
	}

	#[\Override]
	public function getResources(): array
	{
		return [];
	}
}
