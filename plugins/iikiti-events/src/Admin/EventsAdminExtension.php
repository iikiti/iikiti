<?php

declare(strict_types=1);

namespace iikiti\Extension\Events\Admin;

use iikiti\CMS\Admin\AdminExtensionInterface;
use iikiti\CMS\Admin\AdminExtensionTrait;
use iikiti\CMS\Admin\PluginOwnedAdminExtensionInterface;
use iikiti\CMS\ApiResource\AdminMenuItem;
use iikiti\CMS\ApiResource\AdminScreen;
use iikiti\Extension\Events\EventsBundle;

final class EventsAdminExtension implements AdminExtensionInterface, PluginOwnedAdminExtensionInterface
{
	use AdminExtensionTrait;

	public function getPluginSlug(): string
	{
		return EventsBundle::PLUGIN_SLUG;
	}

	public function getMenuItems(): array
	{
		return [
			AdminMenuItem::create(
				label: 'Events & Bookings',
				path: '/events',
				icon: 'calendar',
				priority: 52,
				permission: 'ROLE_SITE_MANAGER',
			),
			AdminMenuItem::create(
				label: 'Resources',
				path: '/events/resources',
				icon: 'clock',
				priority: 53,
				permission: 'ROLE_SITE_MANAGER',
			),
			AdminMenuItem::create(
				label: 'Bookings Roster',
				path: '/events/bookings',
				icon: 'ticket',
				priority: 54,
				permission: 'ROLE_SITE_MANAGER',
			),
			AdminMenuItem::create(
				label: 'Check-In Scanner',
				path: '/events/checkin',
				icon: 'qr-code',
				priority: 55,
				permission: 'ROLE_EDITOR',
			),
		];
	}

	public function getResources(): array
	{
		return [];
	}

	public function getAdminScreens(): array
	{
		$bundle = '/admin-plugins/iikiti-events/dist/admin.js';

		return [
			new AdminScreen(
				path: '/events',
				title: 'Events & Bookings',
				type: 'custom',
				component: 'EventsHub',
				permission: 'ROLE_SITE_MANAGER',
				bundle: $bundle,
			),
			new AdminScreen(
				path: '/events/resources',
				title: 'Bookable Resources',
				type: 'custom',
				component: 'ResourcesHub',
				permission: 'ROLE_SITE_MANAGER',
				bundle: $bundle,
			),
			new AdminScreen(
				path: '/events/bookings',
				title: 'Bookings & Attendee Roster',
				type: 'custom',
				component: 'BookingsRoster',
				permission: 'ROLE_SITE_MANAGER',
				bundle: $bundle,
			),
			new AdminScreen(
				path: '/events/checkin',
				title: 'Ticket Check-In Scanner',
				type: 'custom',
				component: 'CheckinScanner',
				permission: 'ROLE_EDITOR',
				bundle: $bundle,
			),
		];
	}
}
