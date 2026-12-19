<?php

declare(strict_types=1);

namespace iikiti\Extension\WebPush\Admin;

use iikiti\CMS\Admin\AdminExtensionInterface;
use iikiti\CMS\Admin\AdminExtensionTrait;
use iikiti\CMS\Admin\PluginOwnedAdminExtensionInterface;
use iikiti\CMS\ApiResource\AdminMenuItem;
use iikiti\CMS\ApiResource\AdminScreen;
use iikiti\Extension\WebPush\Consent\WebPushConsentDeclarationProvider;

final class WebPushAdminExtension implements AdminExtensionInterface, PluginOwnedAdminExtensionInterface
{
	use AdminExtensionTrait;

	public function getPluginSlug(): string
	{
		return WebPushConsentDeclarationProvider::PLUGIN_SLUG;
	}

	public function getMenuItems(): array
	{
		return [
			AdminMenuItem::create(
				label: 'Web Push',
				path: '/web-push',
				icon: 'bell',
				priority: 69,
				permission: 'ROLE_SITE_MANAGER',
			),
		];
	}

	public function getResources(): array
	{
		return [];
	}

	public function getAdminScreens(): array
	{
		return [
			new AdminScreen(
				path: '/web-push',
				title: 'Web Push Notifications',
				type: 'custom',
				component: 'WebPushHub',
				permission: 'ROLE_SITE_MANAGER',
				bundle: '/admin-plugins/iikiti-web-push/dist/admin.js',
			),
		];
	}
}
