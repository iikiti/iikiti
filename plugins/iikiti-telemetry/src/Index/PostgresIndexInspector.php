<?php

declare(strict_types=1);

namespace iikiti\Extension\Telemetry\Index;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;

/**
 * Partition-aware PostgreSQL index and table usage catalog inspector.
 *
 * Recursively walks `pg_inherits` for BOTH tables (`relkind IN ('r', 'p')`, ignoring views)
 * AND indexes (`relkind IN ('i', 'I')`) so leaf partition stats roll up accurately onto
 * logical root tables and parent partitioned indexes (e.g. `objects`, `content_revisions`).
 *
 * @phpstan-type IndexEntry array{
 *     index_name: string,
 *     table_name: string,
 *     access_method: string,
 *     is_unique: bool,
 *     is_primary: bool,
 *     is_valid: bool,
 *     is_partial: bool,
 *     predicate: ?string,
 *     key_columns: list<string>,
 *     include_columns: list<string>,
 *     idx_scan: int,
 *     idx_tup_read: int,
 *     idx_tup_fetch: int,
 *     size_bytes: int
 * }
 * @phpstan-type TableEntry array{
 *     table_name: string,
 *     is_partitioned: bool,
 *     seq_scan: int,
 *     seq_tup_read: int,
 *     idx_scan: int,
 *     idx_tup_fetch: int,
 *     n_live_tup: int,
 *     table_size_bytes: int
 * }
 * @phpstan-type CatalogSnapshot array{
 *     schema: string,
 *     stats_reset_at: ?string,
 *     stats_age_days: ?float,
 *     tables: array<string, TableEntry>,
 *     indexes: list<IndexEntry>
 * }
 */
final readonly class PostgresIndexInspector
{
	public function __construct(
		private ?Connection $connection = null,
	) {
	}

	/** @return CatalogSnapshot */
	public function inspect(): array
	{
		if (null === $this->connection) {
			return $this->emptySnapshot('');
		}

		try {
			if (!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
				return $this->emptySnapshot('');
			}

			$schema = new ObjectLookupViewBuilder()->resolveSchemaName($this->connection);
		} catch (\Throwable) {
			return $this->emptySnapshot('');
		}

		try {
			[$statsResetAt, $statsAgeDays] = $this->fetchStatsReset();
			$tables = $this->fetchTableStats($schema);
			$indexes = $this->fetchIndexStats($schema);

			return [
				'schema' => $schema,
				'stats_reset_at' => $statsResetAt,
				'stats_age_days' => $statsAgeDays,
				'tables' => $tables,
				'indexes' => $indexes,
			];
		} catch (\Throwable) {
			return $this->emptySnapshot($schema);
		}
	}

	/** @return array{0:?string,1:?float} */
	private function fetchStatsReset(): array
	{
		if (null === $this->connection) {
			return [null, null];
		}

		$row = $this->connection->fetchAssociative(
			'SELECT stats_reset,
				EXTRACT(EPOCH FROM (NOW() - stats_reset)) / 86400.0 AS age_days
			FROM pg_stat_database
			WHERE datname = current_database()',
		);
		if (false === $row || null === $row['stats_reset']) {
			return [null, null];
		}

		return [
			(string) $row['stats_reset'],
			null !== $row['age_days'] ? round((float) $row['age_days'], 2) : null,
		];
	}

	/** @return array<string, TableEntry> */
	private function fetchTableStats(string $schema): array
	{
		if (null === $this->connection) {
			return [];
		}

		// Recursively map every table/partition OID in the schema to its top-level root table OID.
		$sql = <<<'SQL'
				WITH RECURSIVE rel_tree AS (
					SELECT c.oid AS relid, c.oid AS root_oid, c.relname AS root_name, (c.relkind = 'p') AS is_partitioned
					FROM pg_class c
					JOIN pg_namespace n ON n.oid = c.relnamespace
					WHERE n.nspname = :schema
						AND c.relkind IN ('r', 'p')
						AND NOT EXISTS (SELECT 1 FROM pg_inherits i WHERE i.inhrelid = c.oid)
					UNION ALL
					SELECT child.oid AS relid, rt.root_oid, rt.root_name, rt.is_partitioned
					FROM rel_tree rt
					JOIN pg_inherits inh ON inh.inhparent = rt.relid
					JOIN pg_class child ON child.oid = inh.inhrelid
					WHERE child.relkind IN ('r', 'p')
				)
				SELECT
					rt.root_name AS table_name,
					BOOL_OR(rt.is_partitioned) AS is_partitioned,
					COALESCE(SUM(st.seq_scan), 0) AS seq_scan,
					COALESCE(SUM(st.seq_tup_read), 0) AS seq_tup_read,
					COALESCE(SUM(st.idx_scan), 0) AS idx_scan,
					COALESCE(SUM(st.idx_tup_fetch), 0) AS idx_tup_fetch,
					COALESCE(SUM(st.n_live_tup), 0) AS n_live_tup,
					COALESCE(SUM(pg_relation_size(rt.relid)), 0) AS table_size_bytes
				FROM rel_tree rt
				LEFT JOIN pg_stat_user_tables st ON st.relid = rt.relid
				GROUP BY rt.root_name
				ORDER BY rt.root_name
			SQL;

		$rows = $this->connection->fetchAllAssociative($sql, ['schema' => $schema]);
		$tables = [];
		foreach ($rows as $row) {
			$name = (string) $row['table_name'];
			$tables[$name] = [
				'table_name' => $name,
				'is_partitioned' => (bool) $row['is_partitioned'],
				'seq_scan' => (int) $row['seq_scan'],
				'seq_tup_read' => (int) $row['seq_tup_read'],
				'idx_scan' => (int) $row['idx_scan'],
				'idx_tup_fetch' => (int) $row['idx_tup_fetch'],
				'n_live_tup' => (int) $row['n_live_tup'],
				'table_size_bytes' => (int) $row['table_size_bytes'],
			];
		}

		return $tables;
	}

	/** @return list<IndexEntry> */
	private function fetchIndexStats(string $schema): array
	{
		if (null === $this->connection) {
			return [];
		}

		// Recursively map both tables (r/p) and indexes (i/I) to their logical root so
		// leaf partition index scans roll up onto the parent partitioned index.
		$sql = <<<'SQL'
				WITH RECURSIVE rel_tree AS (
					SELECT c.oid AS relid, c.oid AS root_oid, c.relname AS root_name
					FROM pg_class c
					JOIN pg_namespace n ON n.oid = c.relnamespace
					WHERE n.nspname = :schema
						AND c.relkind IN ('r', 'p')
						AND NOT EXISTS (SELECT 1 FROM pg_inherits i WHERE i.inhrelid = c.oid)
					UNION ALL
					SELECT child.oid AS relid, rt.root_oid, rt.root_name
					FROM rel_tree rt
					JOIN pg_inherits inh ON inh.inhparent = rt.relid
					JOIN pg_class child ON child.oid = inh.inhrelid
					WHERE child.relkind IN ('r', 'p')
				),
				idx_tree AS (
					SELECT ic.oid AS idx_oid, ic.oid AS root_idx_oid
					FROM pg_class ic
					JOIN pg_namespace n ON n.oid = ic.relnamespace
					WHERE n.nspname = :schema
						AND ic.relkind IN ('i', 'I')
						AND NOT EXISTS (SELECT 1 FROM pg_inherits i WHERE i.inhrelid = ic.oid)
					UNION ALL
					SELECT child.oid AS idx_oid, it.root_idx_oid
					FROM idx_tree it
					JOIN pg_inherits inh ON inh.inhparent = it.idx_oid
					JOIN pg_class child ON child.oid = inh.inhrelid
					WHERE child.relkind IN ('i', 'I')
				),
				idx_stats AS (
					SELECT
						it.root_idx_oid,
						COALESCE(SUM(sui.idx_scan), 0) AS idx_scan,
						COALESCE(SUM(sui.idx_tup_read), 0) AS idx_tup_read,
						COALESCE(SUM(sui.idx_tup_fetch), 0) AS idx_tup_fetch,
						COALESCE(SUM(pg_relation_size(it.idx_oid)), 0) AS size_bytes
					FROM idx_tree it
					LEFT JOIN pg_stat_user_indexes sui ON sui.indexrelid = it.idx_oid
					GROUP BY it.root_idx_oid
				)
				SELECT
					ic.relname AS index_name,
					rt.root_name AS table_name,
					am.amname AS access_method,
					ix.indisunique AS is_unique,
					ix.indisprimary AS is_primary,
					ix.indisvalid AS is_valid,
					(ix.indpred IS NOT NULL) AS is_partial,
					pg_get_expr(ix.indpred, ix.indrelid) AS predicate,
					COALESCE((
						SELECT json_agg(COALESCE(a.attname, pg_get_indexdef(ix.indexrelid, ord.n::int, true)) ORDER BY ord.n)
						FROM unnest(ix.indkey::int2[]) WITH ORDINALITY AS ord(attnum, n)
						LEFT JOIN pg_attribute a ON a.attrelid = ix.indrelid AND a.attnum = ord.attnum
						WHERE ord.n <= ix.indnkeyatts
					), '[]'::json) AS key_columns_json,
					COALESCE((
						SELECT json_agg(COALESCE(a.attname, '') ORDER BY ord.n)
						FROM unnest(ix.indkey::int2[]) WITH ORDINALITY AS ord(attnum, n)
						LEFT JOIN pg_attribute a ON a.attrelid = ix.indrelid AND a.attnum = ord.attnum
						WHERE ord.n > ix.indnkeyatts
					), '[]'::json) AS include_columns_json,
					COALESCE(st.idx_scan, 0) AS idx_scan,
					COALESCE(st.idx_tup_read, 0) AS idx_tup_read,
					COALESCE(st.idx_tup_fetch, 0) AS idx_tup_fetch,
					COALESCE(st.size_bytes, 0) AS size_bytes
				FROM pg_index ix
				JOIN pg_class ic ON ic.oid = ix.indexrelid
				JOIN pg_namespace n ON n.oid = ic.relnamespace
				JOIN pg_am am ON am.oid = ic.relam
				JOIN rel_tree rt ON rt.relid = ix.indrelid
				LEFT JOIN idx_stats st ON st.root_idx_oid = ix.indexrelid
				WHERE n.nspname = :schema
					AND NOT EXISTS (SELECT 1 FROM pg_inherits inh WHERE inh.inhrelid = ix.indexrelid)
				ORDER BY rt.root_name, ic.relname
			SQL;

		$rows = $this->connection->fetchAllAssociative($sql, ['schema' => $schema]);
		$indexes = [];
		foreach ($rows as $row) {
			$keyCols = $this->decodeColumnList($row['key_columns_json'] ?? '[]');
			$incCols = $this->decodeColumnList($row['include_columns_json'] ?? '[]');
			$indexes[] = [
				'index_name' => (string) $row['index_name'],
				'table_name' => (string) $row['table_name'],
				'access_method' => (string) $row['access_method'],
				'is_unique' => (bool) $row['is_unique'],
				'is_primary' => (bool) $row['is_primary'],
				'is_valid' => (bool) $row['is_valid'],
				'is_partial' => (bool) $row['is_partial'],
				'predicate' => null !== $row['predicate'] ? (string) $row['predicate'] : null,
				'key_columns' => $keyCols,
				'include_columns' => $incCols,
				'idx_scan' => (int) $row['idx_scan'],
				'idx_tup_read' => (int) $row['idx_tup_read'],
				'idx_tup_fetch' => (int) $row['idx_tup_fetch'],
				'size_bytes' => (int) $row['size_bytes'],
			];
		}

		return $indexes;
	}

	/** @return list<string> */
	private function decodeColumnList(mixed $raw): array
	{
		if (!is_string($raw) || '' === $raw) {
			return [];
		}

		try {
			$decoded = json_decode($raw, true, 8, \JSON_THROW_ON_ERROR);
		} catch (\JsonException) {
			return [];
		}

		if (!is_array($decoded)) {
			return [];
		}

		$cols = [];
		foreach ($decoded as $col) {
			if (is_string($col) && '' !== $col) {
				$cols[] = $col;
			}
		}

		return $cols;
	}

	/** @return CatalogSnapshot */
	private function emptySnapshot(string $schema): array
	{
		return [
			'schema' => $schema,
			'stats_reset_at' => null,
			'stats_age_days' => null,
			'tables' => [],
			'indexes' => [],
		];
	}
}
