<?php

declare(strict_types=1);

namespace iikiti\Extension\Telemetry\Settings;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Settings\Schema\SettingsSchema;
use iikiti\CMS\Settings\Schema\SettingsScope;
use iikiti\CMS\Settings\Schema\SettingsStorageAdapterInterface;
use iikiti\Extension\Telemetry\Entity\TelemetrySettings;
use iikiti\Extension\Telemetry\Repository\TelemetrySettingsRepository;

final readonly class TelemetrySettingsStorageAdapter implements SettingsStorageAdapterInterface
{
	public const KEY = 'telemetry_settings';

	public function __construct(
		private EntityManagerInterface $entityManager,
		private TelemetrySettingsRepository $repository,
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
		$settings = $this->repository->findOneBy([]);
		if (!$settings instanceof TelemetrySettings) {
			return [];
		}

		return [
			'anonymousReportEnabled' => $settings->isAnonymousReportEnabled(),
			'reportCadence' => $settings->getReportCadence(),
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
		$settings = $this->repository->findOneBy([]);
		if (!$settings instanceof TelemetrySettings) {
			$settings = new TelemetrySettings();
			$this->entityManager->persist($settings);
		}
		if (is_bool($values['anonymousReportEnabled'] ?? null)) {
			$settings->setAnonymousReportEnabled($values['anonymousReportEnabled']);
		}
		if (is_string($values['reportCadence'] ?? null) && in_array($values['reportCadence'], TelemetrySettings::VALID_CADENCES, true)) {
			$settings->setReportCadence($values['reportCadence']);
		}
	}
}
