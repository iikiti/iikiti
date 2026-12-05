<?php

declare(strict_types=1);

namespace iikiti\Extension\Telemetry\Report;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Plugin\PluginRegistry;
use iikiti\CMS\Telemetry\AnonymousTelemetryContributorInterface;
use iikiti\Extension\Telemetry\Entity\TelemetrySettings;
use iikiti\Extension\Telemetry\Rollup\TelemetrySettingsManager;
use iikiti\Extension\Telemetry\Sanitizer\AttributeSanitizer;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\HttpKernel\Kernel;

/**
 * Builds the PII-free anonymous iikiti telemetry report payload.
 *
 * Never includes hostnames, URLs, paths, IPs, emails, site names, or user IDs.
 */
final class AnonymousReportBuilder
{
	/** @var array<string,float> Upper bounds (ms) for fixed histogram buckets */
	private const array BUCKET_BOUNDS_MS = [
		'b_10ms' => 10.0,
		'b_50ms' => 50.0,
		'b_100ms' => 100.0,
		'b_250ms' => 250.0,
		'b_500ms' => 500.0,
		'b_1000ms' => 1000.0,
		'b_gt_1000ms' => 2500.0,
	];

	/** @var list<AnonymousTelemetryContributorInterface> */
	private array $contributors = [];

	/** @param iterable<AnonymousTelemetryContributorInterface> $contributors */
	public function __construct(
		private readonly TelemetrySettingsManager $settingsManager,
		private readonly AttributeSanitizer $sanitizer,
		private readonly ?Connection $connection = null,
		private readonly ?PluginRegistry $pluginRegistry = null,
		private readonly ?PluginActivationChecker $activationChecker = null,
		#[AutowireIterator('iikiti.telemetry.anonymous_contributor')]
		iterable $contributors = [],
		private readonly ClockInterface $clock = new NativeClock(),
		private readonly ?DatabaseTableNameResolver $tableResolver = null,
	) {
		foreach ($contributors as $contributor) {
			$this->contributors[] = $contributor;
		}
	}

	/** @return array<string,mixed> */
	public function build(?TelemetrySettings $settingsOverride = null): array
	{
		$settings = $settingsOverride ?? $this->settingsManager->getSettingsReadOnly();
		$now = $this->clock->now();
		$cadence = $settings->getReportCadence();
		$windowDays = TelemetrySettings::CADENCE_WEEKLY === $cadence ? 7 : 1;

		return [
			'schema_version' => 1,
			'install_id' => $settings->getInstallId() ?? '',
			'reported_at' => $now->format(\DateTimeInterface::ATOM),
			'cadence' => $cadence,
			'environment' => [
				'iikiti_version' => Kernel::VERSION,
				'php_version' => \PHP_MAJOR_VERSION.'.'.\PHP_MINOR_VERSION.'.'.\PHP_RELEASE_VERSION,
				'db_platform' => $this->resolveDbPlatform(),
				'os_family' => \PHP_OS_FAMILY,
			],
			'enabled_plugins' => $this->collectEnabledPlugins(),
			'scale' => $this->collectScaleCounts(),
			'health_summary' => $this->collectHealthSummary($now, $windowDays),
			'plugins' => $this->collectPluginContributions(),
		];
	}

	/**
	 * Estimates a percentile (0.50 or 0.95) from fixed latency bucket counts.
	 *
	 * @param array{b_10ms:int,b_50ms:int,b_100ms:int,b_250ms:int,b_500ms:int,b_1000ms:int,b_gt_1000ms:int} $buckets
	 */
	public function estimatePercentileMs(array $buckets, float $percentile): ?float
	{
		$total = array_sum($buckets);
		if ($total <= 0) {
			return null;
		}

		$target = $total * $percentile;
		$cumulative = 0;
		$prevBound = 0.0;

		foreach (self::BUCKET_BOUNDS_MS as $key => $upperBound) {
			$count = $buckets[$key];
			$cumulative += $count;
			if ($cumulative >= $target && $count > 0) {
				$pos = ($target - ($cumulative - $count)) / $count;

				return round($prevBound + ($upperBound - $prevBound) * $pos, 2);
			}
			$prevBound = $upperBound;
		}

		return 2500.0;
	}

	private function resolveDbPlatform(): string
	{
		if (null === $this->connection) {
			return 'unknown';
		}

		try {
			return (new \ReflectionClass($this->connection->getDatabasePlatform()))->getShortName();
		} catch (\Throwable) {
			return 'unknown';
		}
	}

	/** @return list<string> */
	private function collectEnabledPlugins(): array
	{
		if (null === $this->pluginRegistry) {
			return [];
		}

		$slugs = [];
		foreach ($this->pluginRegistry->getManifests() as $manifest) {
			$slug = $manifest->slug;
			if (null !== $this->activationChecker) {
				try {
					if (!$this->activationChecker->isActiveForApplication($slug)) {
						continue;
					}
				} catch (\Throwable) {
					continue;
				}
			}
			$slugs[] = $slug;
		}
		sort($slugs);

		return $slugs;
	}

	/** @return array{sites:int,pages:int,users:int} */
	private function collectScaleCounts(): array
	{
		if (null === $this->connection) {
			return ['sites' => 0, 'pages' => 0, 'users' => 0];
		}

		try {
			$table = $this->tableResolver?->resolve('objects') ?? 'objects';
			$rows = $this->connection->fetchAllKeyValue(
				sprintf("SELECT object_type, COUNT(*) FROM %s WHERE object_type IN ('site', 'page', 'user') GROUP BY object_type", $table),
			);

			return [
				'sites' => (int) ($rows['site'] ?? 0),
				'pages' => (int) ($rows['page'] ?? 0),
				'users' => (int) ($rows['user'] ?? 0),
			];
		} catch (\Throwable) {
			return ['sites' => 0, 'pages' => 0, 'users' => 0];
		}
	}

	/** @return array<string,mixed> */
	private function collectHealthSummary(\DateTimeImmutable $now, int $windowDays): array
	{
		if (null === $this->connection) {
			return ['window_days' => $windowDays, 'metrics' => []];
		}

		$since = $now->modify(sprintf('-%d days', max(0, $windowDays - 1)))->format('Y-m-d');

		try {
			$table = $this->tableResolver?->resolve('telemetry_daily_rollups') ?? 'telemetry_daily_rollups';
			$rows = $this->connection->fetchAllAssociative(
				sprintf(
					'SELECT metric_key,
						SUM(total_count) AS total_count,
						SUM(b_10ms) AS b_10ms,
						SUM(b_50ms) AS b_50ms,
						SUM(b_100ms) AS b_100ms,
						SUM(b_250ms) AS b_250ms,
						SUM(b_500ms) AS b_500ms,
						SUM(b_1000ms) AS b_1000ms,
						SUM(b_gt_1000ms) AS b_gt_1000ms
					FROM %s
					WHERE bucket_date >= :since
					GROUP BY metric_key',
					$table,
				),
				['since' => $since],
			);
		} catch (\Throwable) {
			return ['window_days' => $windowDays, 'metrics' => []];
		}

		$metrics = [];
		foreach ($rows as $row) {
			$key = (string) $row['metric_key'];
			$buckets = [
				'b_10ms' => (int) $row['b_10ms'],
				'b_50ms' => (int) $row['b_50ms'],
				'b_100ms' => (int) $row['b_100ms'],
				'b_250ms' => (int) $row['b_250ms'],
				'b_500ms' => (int) $row['b_500ms'],
				'b_1000ms' => (int) $row['b_1000ms'],
				'b_gt_1000ms' => (int) $row['b_gt_1000ms'],
			];
			$metrics[$key] = [
				'count' => (int) $row['total_count'],
				'p50_ms' => $this->estimatePercentileMs($buckets, 0.50),
				'p95_ms' => $this->estimatePercentileMs($buckets, 0.95),
			];
		}

		return [
			'window_days' => $windowDays,
			'metrics' => $metrics,
		];
	}

	/** @return array<string,array<string,int|float|bool|string>> */
	private function collectPluginContributions(): array
	{
		$contributions = [];

		foreach ($this->contributors as $contributor) {
			try {
				$slug = $contributor->getPluginSlug();
				if (null !== $this->activationChecker && !$this->activationChecker->isActiveForApplication($slug)) {
					continue;
				}
				$raw = $contributor->collect();
				$clean = $this->sanitizer->sanitizeContributorPayload($raw);
				if ([] !== $clean) {
					$contributions[$slug] = $clean;
				}
			} catch (\Throwable) {
				// Faulty contributors must never break the anonymous report.
			}
		}

		ksort($contributions);

		return $contributions;
	}
}
