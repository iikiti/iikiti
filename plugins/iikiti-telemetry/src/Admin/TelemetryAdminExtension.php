<?php

declare(strict_types=1);

namespace iikiti\Extension\Telemetry\Admin;

use iikiti\CMS\Admin\AdminExtensionTrait;
use iikiti\CMS\Admin\PluginOwnedAdminExtensionInterface;
use iikiti\CMS\ApiResource\AdminMenuItem;
use iikiti\CMS\ApiResource\AdminScreen;

final class TelemetryAdminExtension implements PluginOwnedAdminExtensionInterface
{
	use AdminExtensionTrait;

	public function getPluginSlug(): string
	{
		return 'iikiti-telemetry';
	}

	public function getMenuItems(): array
	{
		return [
			AdminMenuItem::create(
				label: 'Telemetry',
				path: '/settings/telemetry',
				icon: 'activity',
				priority: 95,
				permission: 'ROLE_ADMIN',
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
			AdminScreen::create(
				path: '/settings/telemetry',
				title: 'Telemetry Settings',
				type: 'form',
				apiPath: '/api/admin/telemetry/settings',
				permission: 'ROLE_ADMIN',
				config: [
					'fields' => [
						['name' => 'anonymous_report_enabled', 'label' => 'Send anonymous product telemetry to iikiti', 'type' => 'boolean'],
						['name' => 'report_cadence', 'label' => 'Anonymous report cadence', 'type' => 'select', 'options' => ['daily', 'weekly']],
					],
				],
			),
		];
	}
}
