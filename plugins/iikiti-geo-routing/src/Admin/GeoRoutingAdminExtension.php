<?php

declare(strict_types=1);

namespace iikiti\Extension\GeoRouting\Admin;

use iikiti\CMS\Admin\AdminExtensionInterface;
use iikiti\CMS\Admin\AdminExtensionTrait;
use iikiti\CMS\Admin\PluginOwnedAdminExtensionInterface;
use iikiti\CMS\ApiResource\AdminMenuItem;
use iikiti\CMS\ApiResource\AdminScreen;
use iikiti\Extension\GeoRouting\GeoRoutingBundle;

final class GeoRoutingAdminExtension implements AdminExtensionInterface, PluginOwnedAdminExtensionInterface
{
	use AdminExtensionTrait;

	public function getPluginSlug(): string
	{
		return GeoRoutingBundle::PLUGIN_SLUG;
	}

	public function getMenuItems(): array
	{
		return [
			AdminMenuItem::create(
				'GeoIP & Routing',
				'/geo-routing',
				'globe',
				74,
				[],
				'ROLE_SITE_MANAGER',
			),
		];
	}

	public function getAdminScreens(): array
	{
		return [
			new AdminScreen(
				path: '/geo-routing',
				title: 'GeoIP & Edge Geo-Routing',
				type: 'custom',
				component: 'GeoRoutingDashboard',
				permission: 'ROLE_SITE_MANAGER',
				description: 'Configure MaxMind GeoLite2 / trusted CDN geo resolution, routing rules, currency/locale suggestions, and live simulator.',
				bundle: '/admin-plugins/iikiti-geo-routing/dist/admin.js',
			),
		];
	}

	public function getResources(): array
	{
		return [];
	}
}
