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
						['name' => 'query_telemetry_enabled', 'label' => 'Enable query pattern & index telemetry', 'type' => 'boolean'],
						['name' => 'plugin_telemetry_sharing_enabled', 'label' => 'Allow central telemetry service to share plugin telemetry', 'type' => 'boolean'],
						['name' => 'opted_out_plugins', 'label' => 'Opted-out plugin slugs (never shared)', 'type' => 'tags'],
					],
				],
			),
			AdminScreen::create(
				path: '/settings/telemetry/database',
				title: 'Database Query & Index Insights',
				type: 'detail',
				apiPath: '/api/admin/telemetry/query-insights',
				permission: 'ROLE_ADMIN',
			),
		];
	}
}
