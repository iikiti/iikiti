<?php

declare(strict_types=1);

namespace iikiti\Extension\Sync\Service;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;

/**
 * Transactional change log using PostgreSQL `xid8` horizons
 * (`prev_horizon <= xact_id AND xact_id < pg_snapshot_xmin(pg_current_snapshot())`)
 * so long-running transactions are never skipped and watermarks advance only
 * after an entire page completes.
 */
final class SyncChangeLogRecorder
{
	public function __construct(
		private readonly Connection $connection,
		private readonly DatabaseTableNameResolver $tableNames,
	) {
	}

	/** @param list<string> $visitedInstanceIds */
	public function record(
		string $type,
		string $itemKey,
		string $siteKey,
		string $op,
		?string $payloadHash,
		string $originInstanceId,
		array $visitedInstanceIds = [],
		?string $correlationId = null,
	): void {
		$this->connection->executeStatement(
			sprintf(
				'INSERT INTO %s (type, item_key, site_key, op, payload_hash, origin_instance_id, visited_instance_ids, sync_correlation_id)
				 VALUES (:type, :key, :siteKey, :op, :hash, :origin, :visited, :corr)',
				$this->tableNames->resolve('sync_change_log'),
			),
			[
				'type' => $type,
				'key' => $itemKey,
				'siteKey' => $siteKey,
				'op' => $op,
				'hash' => $payloadHash,
				'origin' => $originInstanceId,
				'visited' => json_encode(array_values(array_unique([$originInstanceId, ...$visitedInstanceIds])), JSON_THROW_ON_ERROR),
				'corr' => $correlationId,
			],
		);
	}

	/**
	 * Reads committed changes within `[prevHorizon, currentXmin)` ordered by
	 * `(xact_id, seq)`.
	 *
	 * @return array{horizon: string, entries: list<array<string, mixed>>}
	 */
	public function readSinceHorizon(string $prevHorizon, int $limit = 500): array
	{
		$safeHorizon = $this->connection->fetchOne('SELECT pg_snapshot_xmin(pg_current_snapshot())::text');
		$horizon = is_string($safeHorizon) ? $safeHorizon : $prevHorizon;

		$rows = $this->connection->fetchAllAssociative(
			sprintf(
				'SELECT seq, xact_id::text AS xact_id, type, item_key, site_key, op, payload_hash, origin_instance_id, visited_instance_ids, sync_correlation_id, recorded_at
				 FROM %s
				 WHERE xact_id >= CAST(:prev AS xid8) AND xact_id < CAST(:horizon AS xid8)
				 ORDER BY xact_id ASC, seq ASC
				 LIMIT :limit',
				$this->tableNames->resolve('sync_change_log'),
			),
			['prev' => $prevHorizon, 'horizon' => $horizon, 'limit' => $limit],
			['limit' => \Doctrine\DBAL\ParameterType::INTEGER],
		);

		return ['horizon' => $horizon, 'entries' => $rows];
	}

	public function advanceWatermark(int $policyId, string $direction, string $completedHorizon): void
	{
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM);
		$this->connection->executeStatement(
			sprintf(
				'INSERT INTO %s (policy_id, direction, horizon_xid, updated_at)
				 VALUES (:policyId, :direction, CAST(:horizon AS xid8), :now)
				 ON CONFLICT (policy_id, direction) DO UPDATE SET
				   horizon_xid = EXCLUDED.horizon_xid,
				   updated_at = EXCLUDED.updated_at',
				$this->tableNames->resolve('sync_watermarks'),
			),
			[
				'policyId' => $policyId,
				'direction' => $direction,
				'horizon' => $completedHorizon,
				'now' => $now,
			],
		);
	}
}
