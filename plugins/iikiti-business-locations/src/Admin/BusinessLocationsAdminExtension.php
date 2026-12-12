<?php

declare(strict_types=1);

namespace iikiti\Extension\BusinessLocations\Admin;

use iikiti\CMS\Admin\AdminExtensionInterface;
use iikiti\CMS\Admin\AdminExtensionTrait;
use iikiti\CMS\Admin\PluginOwnedAdminExtensionInterface;
use iikiti\CMS\ApiResource\AdminMenuItem;
use iikiti\CMS\ApiResource\AdminScreen;

final class BusinessLocationsAdminExtension implements AdminExtensionInterface, PluginOwnedAdminExtensionInterface
{
	use AdminExtensionTrait;

	public const PLUGIN_SLUG = 'iikiti-business-locations';

	#[\Override]
	public function getPluginSlug(): string
	{
		return self::PLUGIN_SLUG;
	}

	#[\Override]
	public function getMenuItems(): array
	{
		return [
			AdminMenuItem::create(
				'Businesses & Locations',
				'/business-locations',
				'building-2',
				66,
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
				path: '/business-locations',
				title: 'Businesses & Locations',
				type: 'custom',
				component: 'BusinessesLocationsManager',
				permission: 'ROLE_EDITOR',
				description: 'Manage multiple businesses, local locations, custom fields, and dynamic variables.',
				bundle: '/admin-plugins/iikiti-business-locations/dist/admin.js',
			),
		];
	}

	#[\Override]
	public function getResources(): array
	{
		return [];
	}
}
