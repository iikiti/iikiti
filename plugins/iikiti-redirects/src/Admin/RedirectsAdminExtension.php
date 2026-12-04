<?php

declare(strict_types=1);

namespace iikiti\Extension\Redirects\Admin;

use iikiti\CMS\Admin\AdminExtensionInterface;
use iikiti\CMS\Admin\AdminExtensionTrait;
use iikiti\CMS\Admin\PluginOwnedAdminExtensionInterface;
use iikiti\CMS\ApiResource\AdminMenuItem;
use iikiti\CMS\ApiResource\AdminScreen;
use iikiti\Extension\Redirects\Service\RedirectSettings;

final class RedirectsAdminExtension implements AdminExtensionInterface, PluginOwnedAdminExtensionInterface
{
	use AdminExtensionTrait;

	#[\Override]
	public function getPluginSlug(): string
	{
		return RedirectSettings::PLUGIN_SLUG;
	}

	#[\Override]
	public function getMenuItems(): array
	{
		return [
			AdminMenuItem::create(
				'Redirects & 404s',
				'/redirects',
				'arrow-right-left',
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
				path: '/redirects',
				title: 'Redirects & 404s',
				type: 'custom',
				component: 'RedirectsManager',
				permission: 'ROLE_EDITOR',
				description: 'Manage site URL redirects (301/302/410) and resolve 404 broken links.',
				bundle: '/admin-plugins/iikiti-redirects/dist/admin.js',
			),
		];
	}

	#[\Override]
	public function getResources(): array
	{
		return [];
	}
}
