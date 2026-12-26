<?php

declare(strict_types=1);

namespace iikiti\Extension\BrandPortal\Admin;

use iikiti\CMS\Admin\AdminExtensionInterface;
use iikiti\CMS\Admin\AdminExtensionTrait;
use iikiti\CMS\Admin\PluginOwnedAdminExtensionInterface;
use iikiti\CMS\ApiResource\AdminMenuItem;
use iikiti\CMS\ApiResource\AdminScreen;

final class BrandPortalAdminExtension implements AdminExtensionInterface, PluginOwnedAdminExtensionInterface
{
	use AdminExtensionTrait;

	#[\Override]
	public function getPluginSlug(): string
	{
		return 'iikiti-brand-portal';
	}

	#[\Override]
	public function getMenuItems(): array
	{
		return [
			AdminMenuItem::create(
				'Brand portal',
				'/brand-portal',
				'palette',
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
				path: '/brand-portal',
				title: 'Brand portal',
				type: 'custom',
				component: 'BrandPortalManager',
				permission: 'ROLE_EDITOR',
				description: 'External Brand Kits synced with Design Tokens, expiring DAM share/review links, watermarking, and partner download approvals.',
				bundle: '/admin-plugins/iikiti-brand-portal/dist/admin.js',
			),
		];
	}

	#[\Override]
	public function getResources(): array
	{
		return [];
	}
}
