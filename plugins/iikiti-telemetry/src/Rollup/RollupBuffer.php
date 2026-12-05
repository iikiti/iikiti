<?php

declare(strict_types=1);

namespace iikiti\Extension\Telemetry\Rollup;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Service\ResetInterface;

/**
 * In-memory per-request/job accumulator for coarse daily telemetry rollups.
 *
 * Flushes one batched atomic upsert per active request/job when opted in,
 * and never touches the database on consumer nodes or when opted out.
 */
final class RollupBuffer implements ResetInterface
{
	/** @var array<string,array{total:int,b10:int,b50:int,b100:int,b250:int,b500:int,b1000:int,bgt1000:int}> */
	private array $counters = [];

	public function __construct(
		#[Autowire('%application_role%')]
		private readonly string $applicationRole,
		private readonly TelemetrySettingsManager $settingsManager,
		private readonly ?Connection $connection = null,
		private readonly ClockInterface $clock = new NativeClock(),
		private readonly ?DatabaseTableNameResolver $tableResolver = null,
	) {
	}

	public function increment(string $metricKey, ?float $durationMs = null, int $count = 1): void
	{
		if ('consumer' === $this->applicationRole || $count <= 0) {
			return;
		}

		$bucket = $this->counters[$metricKey] ?? [
			'total' => 0,
			'b10' => 0,
			'b50' => 0,
			'b100' => 0,
			'b250' => 0,
			'b500' => 0,
			'b1000' => 0,
			'bgt1000' => 0,
		];

		$bucket['total'] += $count;
		if (null !== $durationMs && is_finite($durationMs)) {
			if ($durationMs <= 10.0) {
				$bucket['b10'] += $count;
			} elseif ($durationMs <= 50.0) {
				$bucket['b50'] += $count;
			} elseif ($durationMs <= 100.0) {
				$bucket['b100'] += $count;
			} elseif ($durationMs <= 250.0) {
				$bucket['b250'] += $count;
			} elseif ($durationMs <= 500.0) {
				$bucket['b500'] += $count;
			} elseif ($durationMs <= 1000.0) {
				$bucket['b1000'] += $count;
			} else {
				$bucket['bgt1000'] += $count;
			}
		}

		$this->counters[$metricKey] = $bucket;
	}

	/** @return array<string,array{total:int,b10:int,b50:int,b100:int,b250:int,b500:int,b1000:int,bgt1000:int}> */
	public function getBuffered(): array
	{
		return $this->counters;
	}

	public function flush(): void
	{
		if ([] === $this->counters) {
			return;
		}

		$pending = $this->counters;
		$this->counters = [];

		if ('consumer' === $this->applicationRole || null === $this->connection) {
			return;
		}

		if (!$this->settingsManager->isAnonymousReportEnabled()) {
			return;
		}

		$date = $this->clock->now()->format('Y-m-d');
		$table = $this->tableResolver?->resolve('telemetry_daily_rollups') ?? 'telemetry_daily_rollups';
		$sql = sprintf(
			'INSERT INTO %1$s
			(bucket_date, metric_key, total_count, b_10ms, b_50ms, b_100ms, b_250ms, b_500ms, b_1000ms, b_gt_1000ms)
			VALUES (:date, :key, :total, :b10, :b50, :b100, :b250, :b500, :b1000, :bgt1000)
			ON CONFLICT (bucket_date, metric_key) DO UPDATE SET
				total_count = %1$s.total_count + EXCLUDED.total_count,
				b_10ms = %1$s.b_10ms + EXCLUDED.b_10ms,
				b_50ms = %1$s.b_50ms + EXCLUDED.b_50ms,
				b_100ms = %1$s.b_100ms + EXCLUDED.b_100ms,
				b_250ms = %1$s.b_250ms + EXCLUDED.b_250ms,
				b_500ms = %1$s.b_500ms + EXCLUDED.b_500ms,
				b_1000ms = %1$s.b_1000ms + EXCLUDED.b_1000ms,
				b_gt_1000ms = %1$s.b_gt_1000ms + EXCLUDED.b_gt_1000ms',
			$table,
		);

		try {
			foreach ($pending as $key => $b) {
				$this->connection->executeStatement($sql, [
					'date' => $date,
					'key' => $key,
					'total' => $b['total'],
					'b10' => $b['b10'],
					'b50' => $b['b50'],
					'b100' => $b['b100'],
					'b250' => $b['b250'],
					'b500' => $b['b500'],
					'b1000' => $b['b1000'],
					'bgt1000' => $b['bgt1000'],
				]);
			}
		} catch (\Throwable) {
			// Rollup persistence must never break a request.
		}
	}

	public function reset(): void
	{
		$this->counters = [];
	}
}
