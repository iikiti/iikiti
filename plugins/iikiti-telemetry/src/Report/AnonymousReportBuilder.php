<?php

declare(strict_types=1);

namespace iikiti\Extension\Telemetry\Report;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Plugin\PluginRegistry;
use iikiti\CMS\Telemetry\AnonymousTelemetryContributorInterface;
use iikiti\Extension\Telemetry\Entity\TelemetrySettings;
use iikiti\Extension\Telemetry\Index\IndexAdvisor;
use iikiti\Extension\Telemetry\Index\SchemaOwnerResolver;
use iikiti\Extension\Telemetry\Rollup\TelemetrySettingsManager;
use iikiti\Extension\Telemetry\Sanitizer\AttributeSanitizer;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\HttpKernel\Kernel;

/**
 * Builds the PII-free anonymous iikiti telemetry report payload (schema v2).
 *
 * Collects across core, first-party, and third-party plugins by default, partitioned by
 * owner so the central iikiti telemetry service can forward per-plugin slices.
 * Strictly enforces global and per-plugin opt-out at the source without transmitting
 * opted-out plugin slugs.
 */
final class AnonymousReportBuilder
{
	public const int SCHEMA_VERSION = 2;
	private const int MAX_SHAPES_PER_OWNER = 30;
	private const int MAX_SHAPES_TOTAL = 150;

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
		private readonly ?IndexAdvisor $indexAdvisor = null,
		private readonly ?SchemaOwnerResolver $ownerResolver = null,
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
		$shareWithPlugins = $settings->isPluginTelemetrySharingEnabled();
		$optedOutMap = array_fill_keys($settings->getOptedOutPlugins(), true);

		$pluginVersions = $this->collectEnabledPluginVersions($shareWithPlugins, $optedOutMap);

		return [
			'schema_version' => self::SCHEMA_VERSION,
			'install_id' => $settings->getInstallId() ?? '',
			'reported_at' => $now->format(\DateTimeInterface::ATOM),
			'cadence' => $cadence,
			'sharing_preferences' => [
				'share_with_plugins' => $shareWithPlugins,
			],
			'environment' => [
				'iikiti_version' => Kernel::VERSION,
				'php_version' => \PHP_MAJOR_VERSION.'.'.\PHP_MINOR_VERSION.'.'.\PHP_RELEASE_VERSION,
				'db_platform' => $this->resolveDbPlatform(),
				'os_family' => \PHP_OS_FAMILY,
			],
			'enabled_plugins' => array_keys($pluginVersions),
			'plugin_versions' => $pluginVersions,
			'scale' => $this->collectScaleCounts(),
			'health_summary' => $this->collectHealthSummary($now, $windowDays),
			'plugins' => $this->collectPluginContributions($shareWithPlugins, $optedOutMap),
			'database_telemetry' => $this->collectDatabaseTelemetry($settings, $windowDays, $shareWithPlugins, $optedOutMap, $pluginVersions),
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
			return new \ReflectionClass($this->connection->getDatabasePlatform())->getShortName();
		} catch (\Throwable) {
			return 'unknown';
		}
	}

	/**
	 * @param array<string,true> $optedOutMap
	 *
	 * @return array<string,string>
	 */
	private function collectEnabledPluginVersions(bool $shareWithPlugins, array $optedOutMap): array
	{
		if (!$shareWithPlugins || null === $this->pluginRegistry) {
			return [];
		}

		$versions = [];
		foreach ($this->pluginRegistry->getManifests() as $manifest) {
			$slug = $manifest->slug;
			if (isset($optedOutMap[$slug])) {
				continue;
			}
			if (null !== $this->activationChecker) {
				try {
					if (!$this->activationChecker->isActiveForApplication($slug)) {
						continue;
					}
				} catch (\Throwable) {
					continue;
				}
			}
			$versions[$slug] = $manifest->version;
		}
		ksort($versions);

		return $versions;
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

	/**
	 * @param array<string,true> $optedOutMap
	 *
	 * @return array<string,array<string,int|float|bool|string>>
	 */
	private function collectPluginContributions(bool $shareWithPlugins, array $optedOutMap): array
	{
		if (!$shareWithPlugins) {
			return [];
		}

		$contributions = [];

		foreach ($this->contributors as $contributor) {
			try {
				$slug = $contributor->getPluginSlug();
				if (isset($optedOutMap[$slug])) {
					continue;
				}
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

	/**
	 * @param array<string,true>   $optedOutMap
	 * @param array<string,string> $pluginVersions
	 *
	 * @return array<string,mixed>
	 */
	private function collectDatabaseTelemetry(
		TelemetrySettings $settings,
		int $windowDays,
		bool $shareWithPlugins,
		array $optedOutMap,
		array $pluginVersions,
	): array {
		if (!$settings->isQueryTelemetryEnabled() || null === $this->indexAdvisor) {
			return ['enabled' => false];
		}

		try {
			$catalog = $this->indexAdvisor->inspectCatalog();
			$insights = $this->indexAdvisor->getQueryInsights(days: $windowDays, limit: self::MAX_SHAPES_TOTAL, catalogOverride: $catalog);
			$inventory = $this->indexAdvisor->getIndexInventory(catalogOverride: $catalog);
		} catch (\Throwable) {
			return ['enabled' => true, 'window_days' => $windowDays, 'by_owner' => []];
		}

		$byOwner = [];
		$totalEmitted = 0;

		/** @var list<array<string,mixed>> $shapes */
		$shapes = is_array($insights['shapes'] ?? null) ? $insights['shapes'] : [];
		foreach ($shapes as $shape) {
			if ($totalEmitted >= self::MAX_SHAPES_TOTAL) {
				break;
			}
			$owner = (string) ($shape['owner'] ?? 'unowned');
			$tier = (string) ($shape['tier'] ?? 'unowned');
			if (!$this->isOwnerPermitted($owner, $tier, $shareWithPlugins, $optedOutMap)) {
				continue;
			}
			if (!$this->areAllShapeReferencesPermitted($shape, $shareWithPlugins, $optedOutMap)) {
				continue;
			}

			if (!isset($byOwner[$owner])) {
				$byOwner[$owner] = [
					'tier' => $tier,
					'plugin_version' => 'core' === $owner ? Kernel::VERSION : ($pluginVersions[$owner] ?? null),
					'query_shapes' => [],
					'index_coverage' => [],
				];
			}
			if (count($byOwner[$owner]['query_shapes']) >= self::MAX_SHAPES_PER_OWNER) {
				continue;
			}

			$byOwner[$owner]['query_shapes'][] = [
				'shape_hash' => $shape['shape_hash'],
				'operation' => $shape['operation'],
				'primary_table' => $shape['primary_table'],
				'object_types' => $shape['object_types'],
				'where_predicates' => $shape['where_predicates'],
				'join_predicates' => $shape['join_predicates'],
				'group_by' => $shape['group_by'],
				'order_by' => $shape['order_by'],
				'total_count' => $shape['total_count'],
				'slow_count' => $shape['slow_count'],
				'avg_duration_ms' => $shape['avg_duration_ms'],
				'max_duration_ms' => $shape['max_duration_ms'],
				'coverage' => $shape['coverage'],
			];
			++$totalEmitted;
		}

		// Attach normalized (name-stripped) index coverage per permitted owner/table.
		/** @var list<array<string,mixed>> $indexes */
		$indexes = is_array($inventory['indexes'] ?? null) ? $inventory['indexes'] : [];
		$indexesByTable = [];
		foreach ($indexes as $idx) {
			$tbl = (string) ($idx['table_name'] ?? '');
			/** @var list<string> $keyCols */
			$keyCols = is_array($idx['key_columns'] ?? null) ? $idx['key_columns'] : [];
			if ('objects' === $tbl && null !== $this->ownerResolver && !$this->areObjectIndexColumnsPermitted($keyCols, $shareWithPlugins, $optedOutMap)) {
				continue;
			}
			$indexesByTable[$tbl][] = [
				'columns' => $keyCols,
				'method' => $idx['access_method'] ?? 'btree',
				'unique' => (bool) ($idx['is_unique'] ?? false),
				'partial' => (bool) ($idx['is_partial'] ?? false),
				'scans' => (int) ($idx['idx_scan'] ?? 0),
			];
		}

		/** @var list<array<string,mixed>> $tables */
		$tables = is_array($inventory['tables'] ?? null) ? $inventory['tables'] : [];
		foreach ($tables as $tblMeta) {
			$owner = (string) ($tblMeta['owner'] ?? 'unowned');
			$tier = (string) ($tblMeta['tier'] ?? 'unowned');
			if (!$this->isOwnerPermitted($owner, $tier, $shareWithPlugins, $optedOutMap)) {
				continue;
			}
			$tblName = (string) ($tblMeta['table_name'] ?? '');
			if ('' === $tblName) {
				continue;
			}

			if (!isset($byOwner[$owner])) {
				$byOwner[$owner] = [
					'tier' => $tier,
					'plugin_version' => 'core' === $owner ? Kernel::VERSION : ($pluginVersions[$owner] ?? null),
					'query_shapes' => [],
					'index_coverage' => [],
				];
			}

			$present = $indexesByTable[$tblName] ?? [];
			$unusedCount = 0;
			foreach ($present as $p) {
				if (0 === $p['scans'] && !$p['unique']) {
					++$unusedCount;
				}
			}

			$byOwner[$owner]['index_coverage'][] = [
				'table' => $tblName,
				'index_count' => count($present),
				'unused_index_count' => $unusedCount,
				'seq_scan' => (int) ($tblMeta['seq_scan'] ?? 0),
				'idx_scan' => (int) ($tblMeta['idx_scan'] ?? 0),
				'present_indexes' => $present,
			];
		}

		ksort($byOwner);

		return [
			'enabled' => true,
			'window_days' => $windowDays,
			'by_owner' => $byOwner,
		];
	}

	/**
	 * Fail-closed check: every table and DbObject discriminator referenced by a query shape
	 * must belong to a permitted owner (never an opted-out plugin or unowned custom table).
	 *
	 * @param array<string,mixed> $shape
	 * @param array<string,true>  $optedOutMap
	 */
	private function areAllShapeReferencesPermitted(array $shape, bool $shareWithPlugins, array $optedOutMap): bool
	{
		if (null === $this->ownerResolver) {
			return true;
		}

		$referencedTables = [];
		if (is_array($shape['tables'] ?? null)) {
			foreach ($shape['tables'] as $t) {
				if (is_string($t)) {
					$referencedTables[$t] = true;
				}
			}
		}
		foreach (['where_predicates', 'group_by', 'order_by'] as $listKey) {
			if (is_array($shape[$listKey] ?? null)) {
				foreach ($shape[$listKey] as $item) {
					if (is_array($item) && is_string($item['table'] ?? null)) {
						$referencedTables[$item['table']] = true;
					}
				}
			}
		}
		if (is_array($shape['join_predicates'] ?? null)) {
			foreach ($shape['join_predicates'] as $j) {
				if (is_array($j)) {
					if (is_string($j['left_table'] ?? null)) {
						$referencedTables[$j['left_table']] = true;
					}
					if (is_string($j['right_table'] ?? null)) {
						$referencedTables[$j['right_table']] = true;
					}
				}
			}
		}

		foreach (array_keys($referencedTables) as $tbl) {
			$desc = $this->ownerResolver->resolveTable($tbl);
			if (!$this->isOwnerPermitted($desc['owner'], $desc['tier'], $shareWithPlugins, $optedOutMap)) {
				return false;
			}
		}

		if (is_array($shape['object_types'] ?? null)) {
			foreach ($shape['object_types'] as $disc) {
				if (!is_string($disc)) {
					continue;
				}
				$desc = $this->ownerResolver->resolveObjectTypeOwner($disc);
				if (!$this->isOwnerPermitted($desc['owner'], $desc['tier'], $shareWithPlugins, $optedOutMap)) {
					return false;
				}
			}
		}

		return true;
	}

	/**
	 * @param list<string>       $keyCols
	 * @param array<string,true> $optedOutMap
	 */
	private function areObjectIndexColumnsPermitted(array $keyCols, bool $shareWithPlugins, array $optedOutMap): bool
	{
		if (null === $this->ownerResolver) {
			return true;
		}

		foreach ($keyCols as $col) {
			$desc = $this->ownerResolver->resolveColumn('objects', $col);
			if (!$this->isOwnerPermitted($desc['owner'], $desc['tier'], $shareWithPlugins, $optedOutMap)) {
				return false;
			}
		}

		return true;
	}

	/** @param array<string,true> $optedOutMap */
	private function isOwnerPermitted(string $owner, string $tier, bool $shareWithPlugins, array $optedOutMap): bool
	{
		if ('core' === $owner) {
			return true;
		}
		if ('unowned' === $tier || 'unowned' === $owner) {
			return false;
		}
		if (!$shareWithPlugins) {
			return false;
		}

		return !isset($optedOutMap[$owner]);
	}
}
