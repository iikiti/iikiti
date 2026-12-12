<?php

declare(strict_types=1);

namespace iikiti\Extension\Communications\Admin;

use iikiti\CMS\Admin\AdminExtensionInterface;
use iikiti\CMS\Admin\AdminExtensionTrait;
use iikiti\CMS\Admin\PluginOwnedAdminExtensionInterface;
use iikiti\CMS\ApiResource\AdminMenuItem;
use iikiti\CMS\ApiResource\AdminScreen;
use iikiti\Extension\Communications\Mail\HubEmailSender;

final class CommunicationsAdminExtension implements AdminExtensionInterface, PluginOwnedAdminExtensionInterface
{
	use AdminExtensionTrait;

	public function getPluginSlug(): string
	{
		return HubEmailSender::PLUGIN_SLUG;
	}

	public function getMenuItems(): array
	{
		return [
			AdminMenuItem::create(
				label: 'Communications',
				path: '/communications',
				icon: 'mail',
				priority: 68,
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
				path: '/communications',
				title: 'Communications',
				type: 'custom',
				component: 'CommunicationsHub',
				permission: 'ROLE_SITE_MANAGER',
				bundle: '/admin-plugins/iikiti-communications/dist/admin.js',
			),
		];
	}
}
