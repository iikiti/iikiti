<?php

declare(strict_types=1);

namespace iikiti\Extension\Telemetry\Settings;

use iikiti\CMS\Settings\Schema\SettingsField;
use iikiti\CMS\Settings\Schema\SettingsSchema;
use iikiti\CMS\Settings\Schema\SettingsSchemaProviderInterface;
use iikiti\CMS\Settings\Schema\SettingsScope;
use iikiti\Extension\Telemetry\Entity\TelemetrySettings;

final readonly class TelemetrySettingsSchemaProvider implements SettingsSchemaProviderInterface
{
	#[\Override]
	public function getSettingsSchemas(): iterable
	{
		return [
			new SettingsSchema(
				namespace: 'plugin.iikiti-telemetry',
				label: 'Telemetry & Analytics',
				scopes: [SettingsScope::Application],
				fields: [
					new SettingsField(key: 'anonymousReportEnabled', type: 'bool', label: 'Enable Opt-In Anonymous Telemetry', default: false, order: 10),
					new SettingsField(key: 'reportCadence', type: 'select', label: 'Report Cadence', default: TelemetrySettings::CADENCE_DAILY, options: [
						['value' => TelemetrySettings::CADENCE_DAILY, 'label' => 'Daily'],
						['value' => TelemetrySettings::CADENCE_WEEKLY, 'label' => 'Weekly'],
					], order: 20),
					new SettingsField(key: 'queryTelemetryEnabled', type: 'bool', label: 'Enable Query Pattern & Index Telemetry', default: false, order: 30),
					new SettingsField(key: 'pluginTelemetrySharingEnabled', type: 'bool', label: 'Share Anonymous Telemetry with Plugins', default: true, order: 40),
					new SettingsField(key: 'optedOutPlugins', type: 'json', label: 'Opted-Out Plugin Slugs', default: [], order: 50),
				],
				pluginSlug: 'iikiti-telemetry',
				description: 'Global opt-in anonymous telemetry reporting settings.',
				requiredRoles: ['ROLE_ADMIN', 'ROLE_SYSTEM'],
				storageAdapterKey: TelemetrySettingsStorageAdapter::KEY,
			),
		];
	}
}
