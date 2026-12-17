<?php

declare(strict_types=1);

namespace iikiti\Extension\Telemetry\Settings;

use iikiti\CMS\Plugin\PluginManifest;
use iikiti\CMS\Settings\Schema\SettingsSchema;
use iikiti\CMS\Settings\Schema\SettingsScope;
use iikiti\CMS\Settings\Schema\SettingsStorageAdapterInterface;
use iikiti\Extension\Telemetry\Entity\TelemetrySettings;
use iikiti\Extension\Telemetry\Rollup\TelemetrySettingsManager;

final readonly class TelemetrySettingsStorageAdapter implements SettingsStorageAdapterInterface
{
	public const KEY = 'telemetry_settings';

	public function __construct(
		private TelemetrySettingsManager $settingsManager,
	) {
	}

	#[\Override]
	public function key(): string
	{
		return self::KEY;
	}

	#[\Override]
	public function lock(SettingsSchema $schema, SettingsScope $scope, int $targetId): void
	{
		// Serialized by settings_state_meta FOR UPDATE in SettingsManager.
	}

	#[\Override]
	public function read(SettingsSchema $schema, SettingsScope $scope, int $targetId): array
	{
		$settings = $this->settingsManager->getSettingsReadOnly();

		return [
			'anonymousReportEnabled' => $settings->isAnonymousReportEnabled(),
			'reportCadence' => $settings->getReportCadence(),
			'queryTelemetryEnabled' => $settings->isQueryTelemetryEnabled(),
			'pluginTelemetrySharingEnabled' => $settings->isPluginTelemetrySharingEnabled(),
			'optedOutPlugins' => $settings->getOptedOutPlugins(),
		];
	}

	#[\Override]
	public function write(
		SettingsSchema $schema,
		SettingsScope $scope,
		int $targetId,
		array $values,
		array $rotatedSecretKeys = [],
		array $clearedSecretKeys = [],
	): void {
		$current = $this->settingsManager->getSettingsReadOnly();

		$anonEnabled = is_bool($values['anonymousReportEnabled'] ?? null) ?
			$values['anonymousReportEnabled'] :
			$current->isAnonymousReportEnabled();

		$cadence = (is_string($values['reportCadence'] ?? null) && in_array($values['reportCadence'], TelemetrySettings::VALID_CADENCES, true)) ?
			$values['reportCadence'] :
			$current->getReportCadence();

		$queryEnabled = is_bool($values['queryTelemetryEnabled'] ?? null) ?
			$values['queryTelemetryEnabled'] :
			$current->isQueryTelemetryEnabled();

		$pluginSharing = is_bool($values['pluginTelemetrySharingEnabled'] ?? null) ?
			$values['pluginTelemetrySharingEnabled'] :
			$current->isPluginTelemetrySharingEnabled();

		$optedOut = $current->getOptedOutPlugins();
		if (array_key_exists('optedOutPlugins', $values)) {
			if (!is_array($values['optedOutPlugins']) || !array_is_list($values['optedOutPlugins'])) {
				throw new \InvalidArgumentException('optedOutPlugins must be a list of plugin slugs.');
			}
			if (count($values['optedOutPlugins']) > 200) {
				throw new \InvalidArgumentException('optedOutPlugins cannot exceed 200 entries.');
			}
			$validated = [];
			foreach ($values['optedOutPlugins'] as $slug) {
				if (!is_string($slug) || 1 !== preg_match(PluginManifest::SLUG_PATTERN, strtolower(trim($slug)))) {
					throw new \InvalidArgumentException('optedOutPlugins must contain valid plugin slugs.');
				}
				$validated[] = strtolower(trim($slug));
			}
			$optedOut = $validated;
		}

		$this->settingsManager->updateSettings(
			$anonEnabled,
			$cadence,
			$queryEnabled,
			$pluginSharing,
			$optedOut,
		);
	}
}
