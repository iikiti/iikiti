<?php

declare(strict_types=1);

namespace iikiti\Extension\Telemetry\Api;

use iikiti\CMS\Audit\AuditRecorder;
use iikiti\Extension\Telemetry\Config\TelemetryConfig;
use iikiti\Extension\Telemetry\Entity\TelemetrySettings;
use iikiti\Extension\Telemetry\Otel\Instruments;
use iikiti\Extension\Telemetry\Report\AnonymousReportBuilder;
use iikiti\Extension\Telemetry\Rollup\TelemetrySettingsManager;
use iikiti\Extension\Telemetry\TelemetryGate;

/**
 * API-first business logic for Telemetry status, settings, and report preview.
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
			'last_attempt_at' => $settings->getLastReportAttemptAt()?->format(\DateTimeInterface::ATOM),
			'last_succeeded_at' => $settings->getLastReportSucceededAt()?->format(\DateTimeInterface::ATOM),
		];
	}

	/**
	 * Strict input allowlist: only anonymous_report_enabled and report_cadence are mutable.
	 *
	 * @param array<string,mixed> $input
	 *
	 * @return array<string,mixed>
	 */
	public function updateSettings(array $input): array
	{
		$allowedKeys = ['anonymous_report_enabled', 'report_cadence'];
		foreach (array_keys($input) as $key) {
			if (!in_array($key, $allowedKeys, true)) {
				throw new \InvalidArgumentException(sprintf('Unknown telemetry setting "%s".', $key));
			}
		}

		$current = $this->settingsManager->getSettingsReadOnly();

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

		$updated = $this->settingsManager->updateSettings($enabled, $cadence);

		$this->auditRecorder?->record(
			summary: 'Updated telemetry settings',
			action: 'updated_configuration',
			objectType: 'telemetry_settings',
			beforeState: [
				'anonymous_report_enabled' => $current->isAnonymousReportEnabled(),
				'report_cadence' => $current->getReportCadence(),
			],
			afterState: [
				'anonymous_report_enabled' => $updated->isAnonymousReportEnabled(),
				'report_cadence' => $updated->getReportCadence(),
			],
		);

		return [
			'install_id' => $updated->getInstallId(),
			'anonymous_report_enabled' => $updated->isAnonymousReportEnabled(),
			'report_cadence' => $updated->getReportCadence(),
			'last_attempt_at' => $updated->getLastReportAttemptAt()?->format(\DateTimeInterface::ATOM),
			'last_succeeded_at' => $updated->getLastReportSucceededAt()?->format(\DateTimeInterface::ATOM),
		];
	}

	/** @return array<string,mixed> */
	public function getReportPreview(): array
	{
		return $this->reportBuilder->build();
	}
}
