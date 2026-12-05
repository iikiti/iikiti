<?php

declare(strict_types=1);

namespace iikiti\Extension\Telemetry\Rollup;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\Batch\BatchSchedule;
use iikiti\Extension\Telemetry\Entity\TelemetrySettings;
use iikiti\Extension\Telemetry\Repository\TelemetrySettingsRepository;
use Psr\Cache\CacheItemPoolInterface;
use Ramsey\Uuid\Uuid;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Manages global TelemetrySettings (site_id = 0) and caches the anonymous-report
 * opt-in flag so opted-out requests incur zero DB queries.
 */
final class TelemetrySettingsManager
{
	private const string CACHE_KEY = 'iikiti_telemetry.anon_report_enabled';

	public function __construct(
		#[Autowire('%application_role%')]
		private readonly string $applicationRole,
		private readonly ?TelemetrySettingsRepository $repository = null,
		private readonly ?EntityManagerInterface $entityManager = null,
		#[Autowire(service: 'cache.database')]
		private readonly ?CacheItemPoolInterface $cache = null,
	) {
	}

	public function isAnonymousReportEnabled(): bool
	{
		if ('consumer' === $this->applicationRole || null === $this->repository) {
			return false;
		}

		if (null !== $this->cache) {
			$item = $this->cache->getItem(self::CACHE_KEY);
			if ($item->isHit()) {
				return true === $item->get();
			}
		}

		try {
			$enabled = $this->repository->findGlobal()?->isAnonymousReportEnabled() ?? false;
		} catch (\Throwable) {
			return false;
		}

		if (null !== $this->cache) {
			$item = $this->cache->getItem(self::CACHE_KEY);
			$item->set($enabled);
			$item->expiresAfter(300);
			$this->cache->save($item);
		}

		return $enabled;
	}

	public function getSettingsReadOnly(): TelemetrySettings
	{
		if ('consumer' !== $this->applicationRole && null !== $this->repository) {
			try {
				$existing = $this->repository->findGlobal();
				if (null !== $existing) {
					return $existing;
				}
			} catch (\Throwable) {
			}
		}

		return (new TelemetrySettings())->
			setInstallId(null)->
			setAnonymousReportEnabled(false)->
			setReportCadence(TelemetrySettings::CADENCE_DAILY);
	}

	public function getOrInitializeSettings(): TelemetrySettings
	{
		if ('consumer' === $this->applicationRole || null === $this->repository || null === $this->entityManager) {
			throw new \RuntimeException('TelemetrySettingsManager requires API database services.');
		}

		$settings = $this->repository->findGlobal();
		if (null !== $settings) {
			return $settings;
		}

		$settings = (new TelemetrySettings())->
			setInstallId(Uuid::uuid4()->toString())->
			setAnonymousReportEnabled(false)->
			setReportCadence(TelemetrySettings::CADENCE_DAILY);
		$settings->setSiteId(0);
		$settings->setCreatorId(0);

		$this->entityManager->persist($settings);
		$this->entityManager->flush();

		return $settings;
	}

	public function updateSettings(bool $anonymousReportEnabled, string $reportCadence): TelemetrySettings
	{
		$settings = $this->getOrInitializeSettings();
		if (null === $settings->getInstallId() || '' === $settings->getInstallId()) {
			$settings->setInstallId(Uuid::uuid4()->toString());
		}
		$settings->setAnonymousReportEnabled($anonymousReportEnabled);
		$settings->setReportCadence($reportCadence);
		$this->syncBatchSchedules($anonymousReportEnabled, $reportCadence);
		$this->entityManager?->flush();
		$this->cache?->deleteItem(self::CACHE_KEY);

		return $settings;
	}

	private function syncBatchSchedules(bool $enabled, string $cadence): void
	{
		if (null === $this->entityManager) {
			return;
		}

		try {
			$repo = $this->entityManager->getRepository(BatchSchedule::class);
		} catch (\Throwable) {
			return;
		}

		$reportCron = TelemetrySettings::CADENCE_WEEKLY === $cadence ? '0 3 * * 0' : '0 3 * * *';
		$this->upsertSchedule($repo, 'Anonymous Telemetry Report', 'telemetry.anonymous_report', $reportCron, $enabled);
		$this->upsertSchedule($repo, 'Prune Telemetry Rollups', 'telemetry.prune_rollups', '0 4 * * *', $enabled);
	}

	/** @param \Doctrine\ORM\EntityRepository<BatchSchedule> $repo */
	private function upsertSchedule(\Doctrine\ORM\EntityRepository $repo, string $name, string $providerKey, string $cron, bool $enabled): void
	{
		$schedule = $repo->findOneBy(['providerKey' => $providerKey, 'scope' => 'global']);
		if ($schedule instanceof BatchSchedule) {
			$schedule->update($name, $providerKey, $cron, 'UTC', 'global', null, [], $enabled, false);

			return;
		}

		if (!$enabled) {
			return;
		}

		$this->entityManager?->persist(new BatchSchedule($name, $providerKey, $cron, 'UTC', 'global', null, [], true, false, null));
	}

	public function recordAttempt(\DateTimeImmutable $at, bool $succeeded): void
	{
		$settings = $this->getOrInitializeSettings();
		$settings->setLastReportAttemptAt($at);
		if ($succeeded) {
			$settings->setLastReportSucceededAt($at);
		}
		$this->entityManager?->flush();
	}
}
