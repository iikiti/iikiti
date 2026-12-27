<?php

declare(strict_types=1);

namespace iikiti\CMS\Transfer\ChangeSet;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;

/**
 * Persistence layer for `config_sync_state` dual-hash (`source_hash`, `target_hash`)
 * baselines keyed by `(source_label, type, item_key)`.
 */
final class ConfigSyncStateStore
{
	public function __construct(
		private readonly Connection $connection,
		private readonly DatabaseTableNameResolver $tableNames,
	) {
	}

	/**
	 * Returns map keyed by `"<type>:<item_key>"` => `['sourceHash' => ..., 'targetHash' => ...]`.
	 *
	 * @return array<string, array{sourceHash: string, targetHash: string}>
	 */
	public function loadForSource(string $sourceLabel): array
	{
		$rows = $this->connection->fetchAllAssociative(
			'SELECT type, item_key, source_hash, target_hash FROM '.$this->tableNames->resolve('config_sync_state').' WHERE source_label = :source',
			['source' => $sourceLabel],
		);

		$state = [];
		foreach ($rows as $row) {
			$key = sprintf('%s:%s', (string) $row['type'], (string) $row['item_key']);
			$state[$key] = [
				'sourceHash' => trim((string) $row['source_hash']),
				'targetHash' => trim((string) $row['target_hash']),
			];
		}

		return $state;
	}

	public function record(
		string $sourceLabel,
		string $type,
		string $itemKey,
		string $sourceHash,
		string $targetHash,
		string $appliedBy = 'system',
	): void {
		$table = $this->tableNames->resolve('config_sync_state');
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM);

		$this->connection->executeStatement(
			sprintf(
				'INSERT INTO %s (source_label, type, item_key, source_hash, target_hash, applied_at, applied_by)
				 VALUES (:source, :type, :key, :sourceHash, :targetHash, :appliedAt, :appliedBy)
				 ON CONFLICT (source_label, type, item_key) DO UPDATE SET
				   source_hash = EXCLUDED.source_hash,
				   target_hash = EXCLUDED.target_hash,
				   applied_at = EXCLUDED.applied_at,
				   applied_by = EXCLUDED.applied_by',
				$table,
			),
			[
				'source' => $sourceLabel,
				'type' => $type,
				'key' => $itemKey,
				'sourceHash' => $sourceHash,
				'targetHash' => $targetHash,
				'appliedAt' => $now,
				'appliedBy' => $appliedBy,
			],
		);
	}

	public function delete(string $sourceLabel, string $type, string $itemKey): void
	{
		$this->connection->executeStatement(
			'DELETE FROM '.$this->tableNames->resolve('config_sync_state').' WHERE source_label = :source AND type = :type AND item_key = :key',
			['source' => $sourceLabel, 'type' => $type, 'key' => $itemKey],
		);
	}
}
