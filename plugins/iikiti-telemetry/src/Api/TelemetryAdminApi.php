<?php

declare(strict_types=1);

namespace iikiti\Extension\Telemetry\Api;

use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Plugin\PluginManifest;
use iikiti\Extension\Telemetry\Config\TelemetryConfig;
use iikiti\Extension\Telemetry\Entity\TelemetrySettings;
use iikiti\Extension\Telemetry\Index\IndexAdvisor;
use iikiti\Extension\Telemetry\Otel\Instruments;
use iikiti\Extension\Telemetry\Report\AnonymousReportBuilder;
use iikiti\Extension\Telemetry\Rollup\TelemetrySettingsManager;
use iikiti\Extension\Telemetry\TelemetryGate;

/**
 * API-first business logic for Telemetry status, settings, query insights, index inventory, and report preview.
 */
final readonly class TelemetryAdminApi
{
	public function __construct(
		private TelemetryGate $gate,
		private TelemetryConfig $config,
		private Instruments $instruments,
		private TelemetrySettingsManager $settingsManager,
		private AnonymousReportBuilder $reportBuilder,
		private ?AuditRecorder $auditRecorder = null,
		private ?IndexAdvisor $indexAdvisor = null,
	) {
	}

	/** @return array<string,mixed> */
	public function getStatus(): array
	{
		$settings = $this->settingsManager->getSettingsReadOnly();

		return [
			'otlp' => [
				'enabled' => $this->gate->isEnabled(),
				'env_enabled' => $this->config->enabled,
				'endpoint' => $this->config->getRedactedOtlpEndpoint(),
				'has_headers' => $this->config->hasOtlpHeaders(),
				'export_timeout_ms' => $this->config->exportTimeoutMs,
				'queue_sample_interval_seconds' => $this->config->queueSampleIntervalSeconds,
				'worker_flush_interval_seconds' => $this->config->workerFlushIntervalSeconds,
				'site_attribute_enabled' => $this->config->siteAttributeEnabled,
				'instruments' => $this->instruments->getCatalogueMetadata(),
			],
			'anonymous_report' => [
				'enabled' => $settings->isAnonymousReportEnabled(),
				'cadence' => $settings->getReportCadence(),
				'remote_endpoint_configured' => null !== $this->config->getValidatedRemoteReportEndpoint(),
				'last_attempt_at' => $settings->getLastReportAttemptAt()?->format(\DateTimeInterface::ATOM),
				'last_succeeded_at' => $settings->getLastReportSucceededAt()?->format(\DateTimeInterface::ATOM),
				'plugin_telemetry_sharing_enabled' => $settings->isPluginTelemetrySharingEnabled(),
				'opted_out_plugins_count' => count($settings->getOptedOutPlugins()),
			],
			'query_telemetry' => [
				'enabled' => $settings->isQueryTelemetryEnabled(),
				'sample_rate' => $this->config->querySampleRate,
				'slow_ms' => $this->config->querySlowMs,
				'max_shapes_per_day' => $this->config->queryMaxShapesPerDay,
			],
		];
	}

	/** @return array<string,mixed> */
	public function getSettings(): array
	{
		$settings = $this->settingsManager->getSettingsReadOnly();

		return [
			'install_id' => $settings->getInstallId(),
			'anonymous_report_enabled' => $settings->isAnonymousReportEnabled(),
			'report_cadence' => $settings->getReportCadence(),
			'valid_cadences' => TelemetrySettings::VALID_CADENCES,
			'query_telemetry_enabled' => $settings->isQueryTelemetryEnabled(),
			'plugin_telemetry_sharing_enabled' => $settings->isPluginTelemetrySharingEnabled(),
			'opted_out_plugins' => $settings->getOptedOutPlugins(),
			'last_attempt_at' => $settings->getLastReportAttemptAt()?->format(\DateTimeInterface::ATOM),
			'last_succeeded_at' => $settings->getLastReportSucceededAt()?->format(\DateTimeInterface::ATOM),
		];
	}

	/**
	 * Strict input allowlist for global telemetry settings.
	 *
	 * @param array<string,mixed> $input
	 *
	 * @return array<string,mixed>
	 */
	public function updateSettings(array $input): array
	{
		$allowedKeys = [
			'anonymous_report_enabled',
			'report_cadence',
			'query_telemetry_enabled',
			'plugin_telemetry_sharing_enabled',
			'opted_out_plugins',
		];
		foreach (array_keys($input) as $key) {
			if (!in_array($key, $allowedKeys, true)) {
				throw new \InvalidArgumentException(sprintf('Unknown telemetry setting "%s".', $key));
			}
		}

		$current = $this->settingsManager->getSettingsReadOnly();
		$beforeState = [
			'anonymous_report_enabled' => $current->isAnonymousReportEnabled(),
			'report_cadence' => $current->getReportCadence(),
			'query_telemetry_enabled' => $current->isQueryTelemetryEnabled(),
			'plugin_telemetry_sharing_enabled' => $current->isPluginTelemetrySharingEnabled(),
			'opted_out_plugins' => $current->getOptedOutPlugins(),
		];

		$enabled = $current->isAnonymousReportEnabled();
		if (array_key_exists('anonymous_report_enabled', $input)) {
			if (!is_bool($input['anonymous_report_enabled'])) {
				throw new \InvalidArgumentException('anonymous_report_enabled must be a boolean.');
			}
			$enabled = $input['anonymous_report_enabled'];
		}

		$cadence = $current->getReportCadence();
		if (array_key_exists('report_cadence', $input)) {
			if (!is_string($input['report_cadence']) || !in_array($input['report_cadence'], TelemetrySettings::VALID_CADENCES, true)) {
				throw new \InvalidArgumentException('report_cadence must be one of: daily, weekly.');
			}
			$cadence = $input['report_cadence'];
		}

		$queryEnabled = $current->isQueryTelemetryEnabled();
		if (array_key_exists('query_telemetry_enabled', $input)) {
			if (!is_bool($input['query_telemetry_enabled'])) {
				throw new \InvalidArgumentException('query_telemetry_enabled must be a boolean.');
			}
			$queryEnabled = $input['query_telemetry_enabled'];
		}

		$pluginSharing = $current->isPluginTelemetrySharingEnabled();
		if (array_key_exists('plugin_telemetry_sharing_enabled', $input)) {
			if (!is_bool($input['plugin_telemetry_sharing_enabled'])) {
				throw new \InvalidArgumentException('plugin_telemetry_sharing_enabled must be a boolean.');
			}
			$pluginSharing = $input['plugin_telemetry_sharing_enabled'];
		}

		$optedOut = $current->getOptedOutPlugins();
		if (array_key_exists('opted_out_plugins', $input)) {
			if (!is_array($input['opted_out_plugins']) || !array_is_list($input['opted_out_plugins'])) {
				throw new \InvalidArgumentException('opted_out_plugins must be a list of plugin slugs.');
			}
			if (count($input['opted_out_plugins']) > 200) {
				throw new \InvalidArgumentException('opted_out_plugins cannot exceed 200 entries.');
			}
			$validated = [];
			foreach ($input['opted_out_plugins'] as $slug) {
				if (!is_string($slug) || 1 !== preg_match(PluginManifest::SLUG_PATTERN, strtolower(trim($slug)))) {
					throw new \InvalidArgumentException('opted_out_plugins must contain valid plugin slugs.');
				}
				$validated[] = strtolower(trim($slug));
			}
			$optedOut = $validated;
		}

		$updated = $this->settingsManager->updateSettings(
			$enabled,
			$cadence,
			$queryEnabled,
			$pluginSharing,
			$optedOut,
		);

		$this->auditRecorder?->record(
			summary: 'Updated telemetry settings',
			action: 'updated_configuration',
			objectType: 'telemetry_settings',
			siteId: 0,
			beforeState: $beforeState,
			afterState: [
				'anonymous_report_enabled' => $updated->isAnonymousReportEnabled(),
				'report_cadence' => $updated->getReportCadence(),
				'query_telemetry_enabled' => $updated->isQueryTelemetryEnabled(),
				'plugin_telemetry_sharing_enabled' => $updated->isPluginTelemetrySharingEnabled(),
				'opted_out_plugins' => $updated->getOptedOutPlugins(),
			],
		);

		return [
			'install_id' => $updated->getInstallId(),
			'anonymous_report_enabled' => $updated->isAnonymousReportEnabled(),
			'report_cadence' => $updated->getReportCadence(),
			'query_telemetry_enabled' => $updated->isQueryTelemetryEnabled(),
			'plugin_telemetry_sharing_enabled' => $updated->isPluginTelemetrySharingEnabled(),
			'opted_out_plugins' => $updated->getOptedOutPlugins(),
			'last_attempt_at' => $updated->getLastReportAttemptAt()?->format(\DateTimeInterface::ATOM),
			'last_succeeded_at' => $updated->getLastReportSucceededAt()?->format(\DateTimeInterface::ATOM),
		];
	}

	/** @return array<string,mixed> */
	public function getReportPreview(): array
	{
		return $this->reportBuilder->build();
	}

	/** @return array<string,mixed> */
	public function getQueryInsights(
		int $days = 7,
		?string $table = null,
		?string $owner = null,
		?string $coverage = null,
		int $limit = 50,
	): array {
		$settings = $this->settingsManager->getSettingsReadOnly();
		if (null === $this->indexAdvisor) {
			return [
				'query_telemetry_enabled' => $settings->isQueryTelemetryEnabled(),
				'window_days' => max(1, min(14, $days)),
				'summary' => ['total_shapes' => 0, 'covered' => 0, 'partially_covered' => 0, 'uncovered' => 0, 'recommendation_count' => 0],
				'shapes' => [],
				'recommendations' => [],
			];
		}

		return array_merge(
			['query_telemetry_enabled' => $settings->isQueryTelemetryEnabled()],
			$this->indexAdvisor->getQueryInsights($days, $table, $owner, $coverage, $limit),
		);
	}

	/** @return array<string,mixed> */
	public function getIndexes(?string $table = null, ?string $owner = null, bool $unusedOnly = false): array
	{
		if (null === $this->indexAdvisor) {
			return [
				'schema' => '',
				'stats_reset_at' => null,
				'stats_age_days' => null,
				'stats_age_warning' => true,
				'tables' => [],
				'indexes' => [],
				'unused_candidates' => [],
				'redundant_candidates' => [],
			];
		}

		return $this->indexAdvisor->getIndexInventory($table, $owner, $unusedOnly);
	}
}
