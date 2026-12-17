<?php

declare(strict_types=1);

namespace iikiti\Extension\Telemetry\Query;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\Extension\Telemetry\Config\TelemetryConfig;
use iikiti\Extension\Telemetry\Doctrine\QueryTelemetryRuntimeState;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Persists buffered query-pattern rollups into `telemetry_query_pattern_rollups`
 * via atomic daily upserts, with re-entrancy pause and daily cardinality guard.
 */
final readonly class QueryPatternFlusher
{
	public function __construct(
		#[Autowire('%application_role%')]
		private string $applicationRole,
		private QueryPatternBuffer $buffer,
		private QueryTelemetryRuntimeState $state,
		private TelemetryConfig $config,
		private ?Connection $connection = null,
		private ClockInterface $clock = new NativeClock(),
		private ?DatabaseTableNameResolver $tableResolver = null,
	) {
	}

	public function flush(): void
	{
		$pending = $this->buffer->drain();
		if ([] === $pending || 'consumer' === $this->applicationRole || null === $this->connection) {
			return;
		}

		$date = $this->clock->now()->format('Y-m-d');
		$table = $this->tableResolver?->resolve('telemetry_query_pattern_rollups') ?? 'telemetry_query_pattern_rollups';

		$this->state->pause();
		$startedTx = false;
		try {
			if (!$this->connection->isTransactionActive()) {
				$this->connection->beginTransaction();
				$startedTx = true;
			}

			$existingToday = (int) $this->connection->fetchOne(
				sprintf('SELECT COUNT(*) FROM %s WHERE bucket_date = :date', $table),
				['date' => $date],
			);
			$capReached = $existingToday >= $this->config->queryMaxShapesPerDay;

			$upsertSql = sprintf(
				'INSERT INTO %1$s
				(bucket_date, shape_hash, operation, primary_table, tables_json, where_predicates_json, join_predicates_json, group_by_json, order_by_json, object_types_json,
				 total_count, sampled_count, slow_count, total_duration_ms, max_duration_ms,
				 b_10ms, b_50ms, b_100ms, b_250ms, b_500ms, b_1000ms, b_gt_1000ms)
				VALUES (:date, :hash, :op, :primary_table, :tables, :where_preds, :join_preds, :group_by, :order_by, :object_types,
				        :total_count, :sampled_count, :slow_count, :total_duration_ms, :max_duration_ms,
				        :b10, :b50, :b100, :b250, :b500, :b1000, :bgt1000)
				ON CONFLICT (bucket_date, shape_hash) DO UPDATE SET
					total_count = %1$s.total_count + EXCLUDED.total_count,
					sampled_count = %1$s.sampled_count + EXCLUDED.sampled_count,
					slow_count = %1$s.slow_count + EXCLUDED.slow_count,
					total_duration_ms = %1$s.total_duration_ms + EXCLUDED.total_duration_ms,
					max_duration_ms = GREATEST(%1$s.max_duration_ms, EXCLUDED.max_duration_ms),
					b_10ms = %1$s.b_10ms + EXCLUDED.b_10ms,
					b_50ms = %1$s.b_50ms + EXCLUDED.b_50ms,
					b_100ms = %1$s.b_100ms + EXCLUDED.b_100ms,
					b_250ms = %1$s.b_250ms + EXCLUDED.b_250ms,
					b_500ms = %1$s.b_500ms + EXCLUDED.b_500ms,
					b_1000ms = %1$s.b_1000ms + EXCLUDED.b_1000ms,
					b_gt_1000ms = %1$s.b_gt_1000ms + EXCLUDED.b_gt_1000ms
				RETURNING (xmax = 0) AS inserted',
				$table,
			);

			$updateOnlySql = sprintf(
				'UPDATE %1$s SET
					total_count = total_count + :total_count,
					sampled_count = sampled_count + :sampled_count,
					slow_count = slow_count + :slow_count,
					total_duration_ms = total_duration_ms + :total_duration_ms,
					max_duration_ms = GREATEST(max_duration_ms, :max_duration_ms),
					b_10ms = b_10ms + :b10,
					b_50ms = b_50ms + :b50,
					b_100ms = b_100ms + :b100,
					b_250ms = b_250ms + :b250,
					b_500ms = b_500ms + :b500,
					b_1000ms = b_1000ms + :b1000,
					b_gt_1000ms = b_gt_1000ms + :bgt1000
				WHERE bucket_date = :date AND shape_hash = :hash',
				$table,
			);

			foreach ($pending as $entry) {
				$shape = $entry['shape'];
				if ($capReached) {
					$this->connection->executeStatement($updateOnlySql, [
						'date' => $date,
						'hash' => $shape->shapeHash,
						'total_count' => $entry['total_count'],
						'sampled_count' => $entry['sampled_count'],
						'slow_count' => $entry['slow_count'],
						'total_duration_ms' => $entry['total_duration_ms'],
						'max_duration_ms' => $entry['max_duration_ms'],
						'b10' => $entry['b10'],
						'b50' => $entry['b50'],
						'b100' => $entry['b100'],
						'b250' => $entry['b250'],
						'b500' => $entry['b500'],
						'b1000' => $entry['b1000'],
						'bgt1000' => $entry['bgt1000'],
					]);
					continue;
				}

				$inserted = (bool) $this->connection->fetchOne($upsertSql, [
					'date' => $date,
					'hash' => $shape->shapeHash,
					'op' => $shape->operation,
					'primary_table' => $shape->primaryTable,
					'tables' => json_encode($shape->tables, \JSON_THROW_ON_ERROR),
					'where_preds' => json_encode($shape->wherePredicates, \JSON_THROW_ON_ERROR),
					'join_preds' => json_encode($shape->joinPredicates, \JSON_THROW_ON_ERROR),
					'group_by' => json_encode($shape->groupBy, \JSON_THROW_ON_ERROR),
					'order_by' => json_encode($shape->orderBy, \JSON_THROW_ON_ERROR),
					'object_types' => json_encode($shape->objectTypes, \JSON_THROW_ON_ERROR),
					'total_count' => $entry['total_count'],
					'sampled_count' => $entry['sampled_count'],
					'slow_count' => $entry['slow_count'],
					'total_duration_ms' => $entry['total_duration_ms'],
					'max_duration_ms' => $entry['max_duration_ms'],
					'b10' => $entry['b10'],
					'b50' => $entry['b50'],
					'b100' => $entry['b100'],
					'b250' => $entry['b250'],
					'b500' => $entry['b500'],
					'b1000' => $entry['b1000'],
					'bgt1000' => $entry['bgt1000'],
				]);
				if ($inserted) {
					++$existingToday;
					if ($existingToday >= $this->config->queryMaxShapesPerDay) {
						$capReached = true;
					}
				}
			}

			if ($startedTx && $this->connection->isTransactionActive()) {
				$this->connection->commit();
			}
		} catch (\Throwable) {
			if ($startedTx && $this->connection->isTransactionActive()) {
				try {
					$this->connection->rollBack();
				} catch (\Throwable) {
				}
			}
		} finally {
			$this->state->resume();
		}
	}
}
