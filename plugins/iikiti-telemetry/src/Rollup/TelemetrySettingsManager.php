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
use Symfony\Contracts\Service\ResetInterface;

/**
 * Manages global TelemetrySettings (site_id = 0) and caches opt-in flags
 * so opted-out requests incur zero DB queries.
 */
final class TelemetrySettingsManager implements ResetInterface
{
	private const string CACHE_KEY = 'iikiti_telemetry.anon_report_enabled';
	private const string QUERY_CACHE_KEY = 'iikiti_telemetry.query_telemetry_enabled';

	private ?bool $memoAnonEnabled = null;
	private ?bool $memoQueryEnabled = null;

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
		if (null !== $this->memoAnonEnabled) {
			return $this->memoAnonEnabled;
		}

		if ('consumer' === $this->applicationRole || null === $this->repository) {
			return $this->memoAnonEnabled = false;
		}

		if (null !== $this->cache) {
			$item = $this->cache->getItem(self::CACHE_KEY);
			if ($item->isHit()) {
				return $this->memoAnonEnabled = (true === $item->get());
			}
		}

		try {
			$enabled = $this->repository->findGlobal()?->isAnonymousReportEnabled() ?? false;
		} catch (\Throwable) {
			return $this->memoAnonEnabled = false;
		}

		if (null !== $this->cache) {
			$item = $this->cache->getItem(self::CACHE_KEY);
			$item->set($enabled);
			$item->expiresAfter(300);
			$this->cache->save($item);
		}

		return $this->memoAnonEnabled = $enabled;
	}

	public function isQueryTelemetryEnabled(): bool
	{
		if (null !== $this->memoQueryEnabled) {
			return $this->memoQueryEnabled;
		}

		if ('consumer' === $this->applicationRole || null === $this->repository) {
			return $this->memoQueryEnabled = false;
		}

		if (null !== $this->cache) {
			$item = $this->cache->getItem(self::QUERY_CACHE_KEY);
			if ($item->isHit()) {
				return $this->memoQueryEnabled = (true === $item->get());
			}
		}

		try {
			$enabled = $this->repository->findGlobal()?->isQueryTelemetryEnabled() ?? false;
		} catch (\Throwable) {
			return $this->memoQueryEnabled = false;
		}

		if (null !== $this->cache) {
			$item = $this->cache->getItem(self::QUERY_CACHE_KEY);
			$item->set($enabled);
			$item->expiresAfter(300);
			$this->cache->save($item);
		}

		return $this->memoQueryEnabled = $enabled;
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

		return new TelemetrySettings()->
			setInstallId(null)->
			setAnonymousReportEnabled(false)->
			setReportCadence(TelemetrySettings::CADENCE_DAILY)->
			setQueryTelemetryEnabled(false)->
			setPluginTelemetrySharingEnabled(true)->
			setOptedOutPlugins([]);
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

		$settings = new TelemetrySettings()->
			setInstallId(Uuid::uuid4()->toString())->
			setAnonymousReportEnabled(false)->
			setReportCadence(TelemetrySettings::CADENCE_DAILY)->
			setQueryTelemetryEnabled(false)->
			setPluginTelemetrySharingEnabled(true)->
			setOptedOutPlugins([]);
		$settings->setSiteId(0);
		$settings->setCreatorId(0);

		$this->entityManager->persist($settings);
		$this->entityManager->flush();

		return $settings;
	}

	/**
	 * @param list<string>|null $optedOutPlugins
	 */
	public function updateSettings(
		bool $anonymousReportEnabled,
		string $reportCadence,
		?bool $queryTelemetryEnabled = null,
		?bool $pluginTelemetrySharingEnabled = null,
		?array $optedOutPlugins = null,
	): TelemetrySettings {
		$settings = $this->getOrInitializeSettings();
		if (null === $settings->getInstallId() || '' === $settings->getInstallId()) {
			$settings->setInstallId(Uuid::uuid4()->toString());
		}
		$settings->setAnonymousReportEnabled($anonymousReportEnabled);
		$settings->setReportCadence($reportCadence);
		if (null !== $queryTelemetryEnabled) {
			$settings->setQueryTelemetryEnabled($queryTelemetryEnabled);
		}
		if (null !== $pluginTelemetrySharingEnabled) {
			$settings->setPluginTelemetrySharingEnabled($pluginTelemetrySharingEnabled);
		}
		if (null !== $optedOutPlugins) {
			$settings->setOptedOutPlugins($optedOutPlugins);
		}

		$this->syncBatchSchedules(
			$settings->isAnonymousReportEnabled(),
			$settings->isQueryTelemetryEnabled(),
			$reportCadence,
		);
		$this->entityManager?->flush();
		$this->invalidateCache();

		return $settings;
	}

	public function invalidateCache(): void
	{
		$this->memoAnonEnabled = null;
		$this->memoQueryEnabled = null;
		$this->cache?->deleteItem(self::CACHE_KEY);
		$this->cache?->deleteItem(self::QUERY_CACHE_KEY);
	}

	public function reset(): void
	{
		$this->memoAnonEnabled = null;
		$this->memoQueryEnabled = null;
	}

	private function syncBatchSchedules(bool $anonEnabled, bool $queryEnabled, string $cadence): void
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
		$this->upsertSchedule($repo, 'Anonymous Telemetry Report', 'telemetry.anonymous_report', $reportCron, $anonEnabled);
		$this->upsertSchedule($repo, 'Prune Telemetry Rollups', 'telemetry.prune_rollups', '0 4 * * *', $anonEnabled || $queryEnabled);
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
