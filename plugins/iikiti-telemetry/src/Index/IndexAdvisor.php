<?php

declare(strict_types=1);

namespace iikiti\Extension\Telemetry\Index;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\Extension\Telemetry\Query\SqlShapeNormalizer;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\NativeClock;

/**
 * Advisory-only index coverage and recommendation engine.
 *
 * Correlates rolled-up query patterns against live PostgreSQL index metadata and usage stats
 * to classify coverage (`covered`, `partially_covered`, `uncovered`), suggest advisory
 * CREATE INDEX DDL, and flag unused or prefix-redundant indexes. Never executes DDL.
 *
 * @phpstan-import-type CatalogSnapshot from PostgresIndexInspector
 * @phpstan-import-type IndexEntry from PostgresIndexInspector
 * @phpstan-import-type TableEntry from PostgresIndexInspector
 */
final readonly class IndexAdvisor
{
	public const float MIN_STATS_AGE_DAYS_FOR_UNUSED = 7.0;
	public const int MIN_LIVE_TUPLES_FOR_RECOMMENDATION = 1000;
	private const string IDENT_PATTERN = '/^[a-z_][a-z0-9_]{0,62}$/';
	private const string FUNC_PATTERN = '/^[a-z][a-z0-9_]{0,31}$/';

	/** @var list<string> */
	private const array RANGE_OPS = [
		SqlShapeNormalizer::OP_LT,
		SqlShapeNormalizer::OP_LTE,
		SqlShapeNormalizer::OP_GT,
		SqlShapeNormalizer::OP_GTE,
		SqlShapeNormalizer::OP_BETWEEN,
		SqlShapeNormalizer::OP_LIKE_PREFIX,
	];

	public function __construct(
		private PostgresIndexInspector $inspector,
		private SchemaOwnerResolver $ownerResolver,
		private ?Connection $connection = null,
		private ClockInterface $clock = new NativeClock(),
		private ?DatabaseTableNameResolver $tableResolver = null,
	) {
	}

	/** @return CatalogSnapshot */
	public function inspectCatalog(): array
	{
		return $this->inspector->inspect();
	}

	/**
	 * @param CatalogSnapshot|null $catalogOverride
	 *
	 * @return array<string,mixed>
	 */
	public function getQueryInsights(
		int $days = 7,
		?string $tableFilter = null,
		?string $ownerFilter = null,
		?string $coverageFilter = null,
		int $limit = 50,
		?array $catalogOverride = null,
	): array {
		$days = max(1, min(14, $days));
		$limit = max(1, min(200, $limit));
		$catalog = $catalogOverride ?? $this->inspector->inspect();
		$rows = $this->fetchAggregatedShapes($days, $tableFilter);

		$indexesByTable = $this->groupIndexesByTable($catalog['indexes']);
		$shapes = [];
		$recommendations = [];
		$coverageCounts = ['covered' => 0, 'partially_covered' => 0, 'uncovered' => 0];

		foreach ($rows as $row) {
			$primaryTable = $row['primary_table'];
			$ownerDesc = $this->ownerResolver->resolveShapeOwner($primaryTable, $row['where_predicates'], $row['object_types']);
			if (null !== $ownerFilter && '' !== $ownerFilter && $ownerDesc['owner'] !== $ownerFilter) {
				continue;
			}

			$tableIndexes = $indexesByTable[$primaryTable] ?? [];
			$tableMeta = $catalog['tables'][$primaryTable] ?? null;
			$coverage = $this->evaluateCoverage(
				$primaryTable,
				$row['where_predicates'],
				$row['group_by'],
				$row['order_by'],
				$row['object_types'],
				$tableIndexes,
			);

			if (null !== $coverageFilter && '' !== $coverageFilter && 'all' !== $coverageFilter && $coverage['status'] !== $coverageFilter) {
				continue;
			}

			++$coverageCounts[$coverage['status']];

			$avgMs = $row['total_count'] > 0 ? round($row['total_duration_ms'] / $row['total_count'], 2) : 0.0;
			$shapeEntry = [
				'shape_hash' => $row['shape_hash'],
				'operation' => $row['operation'],
				'primary_table' => $primaryTable,
				'owner' => $ownerDesc['owner'],
				'tier' => $ownerDesc['tier'],
				'tables' => $row['tables'],
				'where_predicates' => $row['where_predicates'],
				'join_predicates' => $row['join_predicates'],
				'group_by' => $row['group_by'],
				'order_by' => $row['order_by'],
				'object_types' => $row['object_types'],
				'total_count' => $row['total_count'],
				'sampled_count' => $row['sampled_count'],
				'slow_count' => $row['slow_count'],
				'avg_duration_ms' => $avgMs,
				'max_duration_ms' => round($row['max_duration_ms'], 2),
				'total_duration_ms' => round($row['total_duration_ms'], 2),
				'coverage' => $coverage['status'],
				'matching_indexes' => $coverage['matching_indexes'],
			];

			$shapes[] = $shapeEntry;

			if ('covered' !== $coverage['status']) {
				$liveTuples = $tableMeta['n_live_tup'] ?? 0;
				$shouldRecommend = $row['slow_count'] > 0 || $liveTuples >= self::MIN_LIVE_TUPLES_FOR_RECOMMENDATION || null === $tableMeta;
				if ($shouldRecommend) {
					$ddl = $this->buildAdvisoryDdl(
						$catalog['schema'] ?: 'public',
						$primaryTable,
						$tableMeta['is_partitioned'] ?? false,
						$row['where_predicates'],
						$row['group_by'],
						$row['order_by'],
						$row['object_types'],
					);
					if (null !== $ddl) {
						$recommendations[] = [
							'shape_hash' => $row['shape_hash'],
							'table' => $primaryTable,
							'owner' => $ownerDesc['owner'],
							'tier' => $ownerDesc['tier'],
							'coverage' => $coverage['status'],
							'impact_ms' => round($row['total_duration_ms'], 2),
							'slow_count' => $row['slow_count'],
							'suggested_columns' => $ddl['columns'],
							'access_method' => $ddl['method'],
							'ddl' => $ddl['ddl'],
							'note' => $ddl['note'],
						];
					}
				}
			}

			if (count($shapes) >= $limit) {
				break;
			}
		}

		return [
			'window_days' => $days,
			'summary' => [
				'total_shapes' => count($shapes),
				'covered' => $coverageCounts['covered'],
				'partially_covered' => $coverageCounts['partially_covered'],
				'uncovered' => $coverageCounts['uncovered'],
				'recommendation_count' => count($recommendations),
			],
			'shapes' => $shapes,
			'recommendations' => $recommendations,
		];
	}

	/**
	 * @param CatalogSnapshot|null $catalogOverride
	 *
	 * @return array<string,mixed>
	 */
	public function getIndexInventory(
		?string $tableFilter = null,
		?string $ownerFilter = null,
		bool $unusedOnly = false,
		?array $catalogOverride = null,
	): array {
		$catalog = $catalogOverride ?? $this->inspector->inspect();
		$statsAgeDays = $catalog['stats_age_days'];
		$statsAgeWarning = null === $statsAgeDays || $statsAgeDays < self::MIN_STATS_AGE_DAYS_FOR_UNUSED;

		$tablesOut = [];
		foreach ($catalog['tables'] as $tableName => $tableMeta) {
			if (null !== $tableFilter && '' !== $tableFilter && $tableName !== $tableFilter) {
				continue;
			}
			$ownerDesc = $this->ownerResolver->resolveTable($tableName);
			if (null !== $ownerFilter && '' !== $ownerFilter && $ownerDesc['owner'] !== $ownerFilter) {
				continue;
			}
			$tablesOut[] = array_merge($tableMeta, [
				'owner' => $ownerDesc['owner'],
				'tier' => $ownerDesc['tier'],
			]);
		}

		$indexesOut = [];
		$unusedCandidates = [];
		$indexesByTable = $this->groupIndexesByTable($catalog['indexes']);

		foreach ($catalog['indexes'] as $idx) {
			$tableName = $idx['table_name'];
			if (null !== $tableFilter && '' !== $tableFilter && $tableName !== $tableFilter) {
				continue;
			}
			$ownerDesc = $this->ownerResolver->resolveTable($tableName);
			if (null !== $ownerFilter && '' !== $ownerFilter && $ownerDesc['owner'] !== $ownerFilter) {
				continue;
			}

			$isUnused = !$idx['is_primary'] && !$idx['is_unique'] && 0 === $idx['idx_scan'];
			if ($unusedOnly && !$isUnused) {
				continue;
			}

			$entry = array_merge($idx, [
				'owner' => $ownerDesc['owner'],
				'tier' => $ownerDesc['tier'],
				'is_unused_candidate' => $isUnused,
			]);
			$indexesOut[] = $entry;

			if ($isUnused) {
				$unusedCandidates[] = [
					'index_name' => $idx['index_name'],
					'table_name' => $tableName,
					'owner' => $ownerDesc['owner'],
					'key_columns' => $idx['key_columns'],
					'size_bytes' => $idx['size_bytes'],
					'stats_age_warning' => $statsAgeWarning,
				];
			}
		}

		$redundantCandidates = $this->detectRedundantIndexes($indexesByTable, $tableFilter, $ownerFilter);

		return [
			'schema' => $catalog['schema'],
			'stats_reset_at' => $catalog['stats_reset_at'],
			'stats_age_days' => $statsAgeDays,
			'stats_age_warning' => $statsAgeWarning,
			'tables' => $tablesOut,
			'indexes' => $indexesOut,
			'unused_candidates' => $unusedCandidates,
			'redundant_candidates' => $redundantCandidates,
		];
	}

	/**
	 * Evaluates whether existing valid indexes on `$table` cover the shape's predicates,
	 * `GROUP BY`, and `ORDER BY`.
	 *
	 * @param list<array{table:string,column:string,op:string,func?:string}>                $wherePredicates
	 * @param list<array{table:string,column:string,func?:string}>                          $groupBy
	 * @param list<array{table:string,column:string,dir:string,nulls?:string,func?:string}> $orderBy
	 * @param list<string>                                                                  $objectTypes
	 * @param list<IndexEntry>                                                              $tableIndexes
	 *
	 * @return array{status:'covered'|'partially_covered'|'uncovered',matching_indexes:list<string>}
	 */
	public function evaluateCoverage(
		string $table,
		array $wherePredicates,
		array $groupBy,
		array $orderBy,
		array $objectTypes,
		array $tableIndexes,
	): array {
		$eqCols = [];
		$rangeCols = [];
		$jsonbCols = [];
		$hasFuncPredicate = false;

		foreach ($wherePredicates as $pred) {
			if ($pred['table'] !== $table) {
				continue;
			}
			if (isset($pred['func']) && '' !== $pred['func']) {
				// Function-wrapped columns (e.g. LOWER(email)) are not satisfied by plain column B-tree indexes.
				$hasFuncPredicate = true;
				continue;
			}
			if (in_array($pred['op'], [SqlShapeNormalizer::OP_EQ, SqlShapeNormalizer::OP_IN], true)) {
				$eqCols[$pred['column']] = true;
			} elseif (in_array($pred['op'], self::RANGE_OPS, true)) {
				$rangeCols[$pred['column']] = true;
			} elseif (SqlShapeNormalizer::OP_JSONB_CONTAINS === $pred['op']) {
				$jsonbCols[$pred['column']] = true;
			}
		}

		$groupCols = [];
		foreach ($groupBy as $gb) {
			if ($gb['table'] === $table) {
				if (isset($gb['func']) && '' !== $gb['func']) {
					$hasFuncPredicate = true;
				} else {
					$groupCols[] = $gb['column'];
				}
			}
		}
		$orderCols = [];
		foreach ($orderBy as $ob) {
			if ($ob['table'] === $table) {
				if (isset($ob['func']) && '' !== $ob['func']) {
					$hasFuncPredicate = true;
				} else {
					$orderCols[] = $ob['column'];
				}
			}
		}

		$eqList = array_keys($eqCols);
		$rangeList = array_keys($rangeCols);
		$jsonbList = array_keys($jsonbCols);

		if ([] === $eqList && [] === $rangeList && [] === $jsonbList && [] === $groupCols && [] === $orderCols) {
			return ['status' => $hasFuncPredicate ? 'uncovered' : 'covered', 'matching_indexes' => []];
		}

		$fullMatches = [];
		$partialMatches = [];

		foreach ($tableIndexes as $idx) {
			if (!$idx['is_valid'] || [] === $idx['key_columns']) {
				continue;
			}
			if ($idx['is_partial'] && !$this->partialPredicateSatisfied($idx['predicate'], $wherePredicates, $objectTypes)) {
				continue;
			}

			if ('gin' === $idx['access_method']) {
				if ([] !== $jsonbList && array_intersect($jsonbList, $idx['key_columns']) === $jsonbList) {
					if ([] === $eqList && [] === $rangeList && [] === $groupCols && [] === $orderCols) {
						$fullMatches[] = $idx['index_name'];
					} else {
						$partialMatches[] = $idx['index_name'];
					}
				}
				continue;
			}

			if ('btree' !== $idx['access_method']) {
				continue;
			}

			$keys = $idx['key_columns'];
			// Count how many leading index columns match equality predicates.
			$pos = 0;
			$matchedEq = [];
			while ($pos < count($keys) && isset($eqCols[$keys[$pos]])) {
				$matchedEq[$keys[$pos]] = true;
				++$pos;
			}

			$allEqMatched = count($matchedEq) === count($eqList);
			$trailingMatched = true;

			if ($allEqMatched) {
				// Next column may satisfy a range predicate or GROUP BY / ORDER BY prefix.
				if ([] !== $rangeList) {
					$trailingMatched = isset($keys[$pos]) && isset($rangeCols[$keys[$pos]]);
				} elseif ([] !== $orderCols) {
					$trailingMatched = $this->matchesPrefixAt($keys, $pos, $orderCols);
				} elseif ([] !== $groupCols) {
					$trailingMatched = $this->matchesPrefixAt($keys, $pos, $groupCols);
				}

				if ($trailingMatched) {
					if ([] === $jsonbList) {
						$fullMatches[] = $idx['index_name'];
					} else {
						$partialMatches[] = $idx['index_name'];
					}
					continue;
				}
			}

			if ($pos > 0 || ([] === $eqList && isset($keys[0]) && (isset($rangeCols[$keys[0]]) || in_array($keys[0], $orderCols, true) || in_array($keys[0], $groupCols, true)))) {
				$partialMatches[] = $idx['index_name'];
			}
		}

		if ([] !== $fullMatches) {
			return ['status' => $hasFuncPredicate ? 'partially_covered' : 'covered', 'matching_indexes' => $fullMatches];
		}
		if ([] !== $partialMatches) {
			return ['status' => 'partially_covered', 'matching_indexes' => $partialMatches];
		}

		return ['status' => 'uncovered', 'matching_indexes' => []];
	}

	/**
	 * Generates advisory-only PostgreSQL DDL for an uncovered/partially-covered shape.
	 *
	 * @param list<array{table:string,column:string,op:string,func?:string}>                $wherePredicates
	 * @param list<array{table:string,column:string,func?:string}>                          $groupBy
	 * @param list<array{table:string,column:string,dir:string,nulls?:string,func?:string}> $orderBy
	 * @param list<string>                                                                  $objectTypes
	 *
	 * @return array{columns:list<string>,method:string,ddl:string,note:?string}|null
	 */
	public function buildAdvisoryDdl(
		string $schema,
		string $table,
		bool $isPartitioned,
		array $wherePredicates,
		array $groupBy,
		array $orderBy,
		array $objectTypes,
	): ?array {
		if (1 !== preg_match(self::IDENT_PATTERN, $schema) || 1 !== preg_match(self::IDENT_PATTERN, $table)) {
			return null;
		}

		$eqCols = [];
		$rangeCols = [];
		$jsonbCols = [];

		foreach ($wherePredicates as $pred) {
			if ($pred['table'] !== $table || 1 !== preg_match(self::IDENT_PATTERN, $pred['column'])) {
				continue;
			}
			$func = $pred['func'] ?? null;
			if (null !== $func && '' !== $func) {
				if (1 !== preg_match(self::FUNC_PATTERN, $func)) {
					continue;
				}
				$expr = sprintf('%s(%s)', $func, $pred['column']);
			} else {
				$expr = $pred['column'];
			}
			if (in_array($pred['op'], [SqlShapeNormalizer::OP_EQ, SqlShapeNormalizer::OP_IN], true)) {
				$eqCols[$expr] = true;
			} elseif (in_array($pred['op'], self::RANGE_OPS, true)) {
				$rangeCols[$expr] = true;
			} elseif (SqlShapeNormalizer::OP_JSONB_CONTAINS === $pred['op']) {
				$jsonbCols[$pred['column']] = true;
			}
		}

		// JSONB @> recommendation -> GIN
		if ([] !== $jsonbCols && [] === $eqCols && [] === $rangeCols) {
			$col = array_key_first($jsonbCols);
			$idxName = $this->buildIndexName($table, [$col]);
			$concurrently = $isPartitioned ? '' : 'CONCURRENTLY ';

			return [
				'columns' => [$col],
				'method' => 'gin',
				'ddl' => sprintf('CREATE INDEX %s%s ON %s.%s USING gin (%s);', $concurrently, $idxName, $schema, $table, $col),
				'note' => $isPartitioned ? 'Partitioned table: PostgreSQL does not support CONCURRENTLY on partitioned parents; for zero-downtime rollout create CONCURRENTLY on each partition and ALTER INDEX ... ATTACH PARTITION.' : null,
			];
		}

		// B-tree column order: Equality (site_id first if present) -> Range or ORDER BY / GROUP BY.
		$orderedCols = [];
		if (isset($eqCols['site_id'])) {
			$orderedCols[] = 'site_id';
			unset($eqCols['site_id']);
		}
		$remainingEq = array_keys($eqCols);
		sort($remainingEq);
		foreach ($remainingEq as $col) {
			$orderedCols[] = $col;
		}

		$rangeList = array_keys($rangeCols);
		sort($rangeList);
		if ([] !== $rangeList) {
			if (!in_array($rangeList[0], $orderedCols, true)) {
				$orderedCols[] = $rangeList[0];
			}
		} elseif ([] !== $orderBy) {
			foreach ($orderBy as $ob) {
				if ($ob['table'] !== $table || 1 !== preg_match(self::IDENT_PATTERN, $ob['column'])) {
					continue;
				}
				$expr = (isset($ob['func']) && '' !== $ob['func'] && 1 === preg_match(self::FUNC_PATTERN, $ob['func'])) ?
					sprintf('%s(%s)', $ob['func'], $ob['column']) :
					$ob['column'];
				if (!in_array($expr, $orderedCols, true)) {
					$orderedCols[] = $expr;
				}
			}
		} elseif ([] !== $groupBy) {
			foreach ($groupBy as $gb) {
				if ($gb['table'] !== $table || 1 !== preg_match(self::IDENT_PATTERN, $gb['column'])) {
					continue;
				}
				$expr = (isset($gb['func']) && '' !== $gb['func'] && 1 === preg_match(self::FUNC_PATTERN, $gb['func'])) ?
					sprintf('%s(%s)', $gb['func'], $gb['column']) :
					$gb['column'];
				if (!in_array($expr, $orderedCols, true)) {
					$orderedCols[] = $expr;
				}
			}
		}

		$whereClause = '';
		if ('objects' === $table && 1 === count($objectTypes) && 1 === preg_match(self::IDENT_PATTERN, $objectTypes[0])) {
			$whereClause = sprintf(" WHERE object_type = '%s'", $objectTypes[0]);
			$orderedCols = array_values(array_filter($orderedCols, static fn (string $c): bool => 'object_type' !== $c));
		}

		$orderedCols = array_slice($orderedCols, 0, 5);
		if ([] === $orderedCols) {
			return null;
		}

		$idxName = $this->buildIndexName($table, $orderedCols);
		$concurrently = $isPartitioned ? '' : 'CONCURRENTLY ';

		$note = $isPartitioned ?
			'Partitioned table: PostgreSQL does not support CONCURRENTLY directly on partitioned parents. For zero-downtime production rollout, create CONCURRENTLY on leaf partitions and attach via ALTER INDEX ... ATTACH PARTITION. Global UNIQUE indexes on partitioned tables must include partition keys.' :
			null;

		return [
			'columns' => $orderedCols,
			'method' => 'btree',
			'ddl' => sprintf(
				'CREATE INDEX %s%s ON %s.%s (%s)%s;',
				$concurrently,
				$idxName,
				$schema,
				$table,
				implode(', ', $orderedCols),
				$whereClause,
			),
			'note' => $note,
		];
	}

	/**
	 * @param list<string> $indexKeys
	 * @param list<string> $targetCols
	 */
	private function matchesPrefixAt(array $indexKeys, int $offset, array $targetCols): bool
	{
		foreach ($targetCols as $i => $col) {
			if (!isset($indexKeys[$offset + $i]) || $indexKeys[$offset + $i] !== $col) {
				return false;
			}
		}

		return true;
	}

	/**
	 * @param list<array{table:string,column:string,op:string}> $wherePredicates
	 * @param list<string>                                      $objectTypes
	 */
	private function partialPredicateSatisfied(?string $predicate, array $wherePredicates, array $objectTypes): bool
	{
		if (null === $predicate || '' === trim($predicate)) {
			return true;
		}

		// Simple check for `object_type = 'xxx'` partial indexes on `objects`.
		if (1 === preg_match('/object_type\s*=\s*\'([a-z0-9_]+)\'/i', $predicate, $m)) {
			return in_array(strtolower($m[1]), $objectTypes, true);
		}

		// Simple check for `col IS NOT NULL` partial indexes.
		if (1 === preg_match('/\(?([a-z_][a-z0-9_]*)\s+IS\s+NOT\s+NULL\)?/i', $predicate, $m)) {
			$col = strtolower($m[1]);
			foreach ($wherePredicates as $pred) {
				if ($pred['column'] === $col && SqlShapeNormalizer::OP_IS_NULL !== $pred['op']) {
					return true;
				}
			}

			return false;
		}

		return false;
	}

	/**
	 * @param array<string, list<IndexEntry>> $indexesByTable
	 *
	 * @return list<array<string,mixed>>
	 */
	private function detectRedundantIndexes(array $indexesByTable, ?string $tableFilter, ?string $ownerFilter): array
	{
		$redundant = [];
		foreach ($indexesByTable as $tableName => $indexes) {
			if (null !== $tableFilter && '' !== $tableFilter && $tableName !== $tableFilter) {
				continue;
			}
			$ownerDesc = $this->ownerResolver->resolveTable($tableName);
			if (null !== $ownerFilter && '' !== $ownerFilter && $ownerDesc['owner'] !== $ownerFilter) {
				continue;
			}

			foreach ($indexes as $a) {
				if ($a['is_primary'] || $a['is_unique'] || 'btree' !== $a['access_method'] || [] === $a['key_columns']) {
					continue;
				}
				foreach ($indexes as $b) {
					if ($a['index_name'] === $b['index_name'] || 'btree' !== $b['access_method']) {
						continue;
					}
					if ($a['predicate'] !== $b['predicate']) {
						continue;
					}
					$bCount = count($b['key_columns']);
					$aCount = count($a['key_columns']);
					$isStrictPrefix = $bCount > $aCount && array_slice($b['key_columns'], 0, $aCount) === $a['key_columns'];
					$isExactDuplicate = $bCount === $aCount && $b['key_columns'] === $a['key_columns'] && $a['index_name'] > $b['index_name'];
					if ($isStrictPrefix || $isExactDuplicate) {
						$redundant[] = [
							'index_name' => $a['index_name'],
							'table_name' => $tableName,
							'owner' => $ownerDesc['owner'],
							'key_columns' => $a['key_columns'],
							'covered_by' => $b['index_name'],
							'covered_by_columns' => $b['key_columns'],
						];
						break;
					}
				}
			}
		}

		return $redundant;
	}

	/**
	 * @param list<IndexEntry> $indexes
	 *
	 * @return array<string, list<IndexEntry>>
	 */
	private function groupIndexesByTable(array $indexes): array
	{
		$byTable = [];
		foreach ($indexes as $idx) {
			$byTable[$idx['table_name']][] = $idx;
		}

		return $byTable;
	}

	/** @param list<string> $cols */
	private function buildIndexName(string $table, array $cols): string
	{
		$safeTable = trim(preg_replace('/[^a-z0-9_]+/', '_', strtolower($table)) ?? $table, '_');
		$safeCols = array_map(
			static fn (string $c): string => trim(preg_replace('/[^a-z0-9_]+/', '_', strtolower($c)) ?? $c, '_'),
			$cols,
		);
		$base = 'idx_adv_'.$safeTable.'_'.implode('_', $safeCols);

		return strlen($base) > 63 ? substr($base, 0, 54).'_'.substr(hash('sha256', $base), 0, 8) : $base;
	}

	/**
	 * @return list<array{
	 *     shape_hash: string,
	 *     operation: string,
	 *     primary_table: string,
	 *     tables: list<string>,
	 *     where_predicates: list<array{table:string,column:string,op:string,func?:string}>,
	 *     join_predicates: list<array{left_table:string,left_column:string,right_table:string,right_column:string}>,
	 *     group_by: list<array{table:string,column:string,func?:string}>,
	 *     order_by: list<array{table:string,column:string,dir:string,nulls?:string,func?:string}>,
	 *     object_types: list<string>,
	 *     total_count: int,
	 *     sampled_count: int,
	 *     slow_count: int,
	 *     total_duration_ms: float,
	 *     max_duration_ms: float
	 * }>
	 */
	private function fetchAggregatedShapes(int $days, ?string $tableFilter): array
	{
		if (null === $this->connection) {
			return [];
		}

		$since = $this->clock->now()->modify(sprintf('-%d days', max(0, $days - 1)))->format('Y-m-d');
		$table = $this->tableResolver?->resolve('telemetry_query_pattern_rollups') ?? 'telemetry_query_pattern_rollups';

		$where = 'bucket_date >= :since';
		$params = ['since' => $since];
		if (null !== $tableFilter && '' !== $tableFilter) {
			$where .= ' AND primary_table = :primary_table';
			$params['primary_table'] = $tableFilter;
		}

		try {
			$rows = $this->connection->fetchAllAssociative(
				sprintf(
					'SELECT
						shape_hash,
						MAX(operation) AS operation,
						MAX(primary_table) AS primary_table,
						MAX(tables_json::text) AS tables_json,
						MAX(where_predicates_json::text) AS where_predicates_json,
						MAX(join_predicates_json::text) AS join_predicates_json,
						MAX(group_by_json::text) AS group_by_json,
						MAX(order_by_json::text) AS order_by_json,
						MAX(object_types_json::text) AS object_types_json,
						SUM(total_count) AS total_count,
						SUM(sampled_count) AS sampled_count,
						SUM(slow_count) AS slow_count,
						SUM(total_duration_ms) AS total_duration_ms,
						MAX(max_duration_ms) AS max_duration_ms
					FROM %s
					WHERE %s
					GROUP BY shape_hash
					ORDER BY SUM(total_duration_ms) DESC
					LIMIT 500',
					$table,
					$where,
				),
				$params,
			);
		} catch (\Throwable) {
			return [];
		}

		$out = [];
		foreach ($rows as $r) {
			$out[] = [
				'shape_hash' => trim((string) $r['shape_hash']),
				'operation' => (string) $r['operation'],
				'primary_table' => (string) $r['primary_table'],
				'tables' => $this->decodeJsonList((string) $r['tables_json']),
				'where_predicates' => $this->decodeJsonList((string) $r['where_predicates_json']),
				'join_predicates' => $this->decodeJsonList((string) $r['join_predicates_json']),
				'group_by' => $this->decodeJsonList((string) $r['group_by_json']),
				'order_by' => $this->decodeJsonList((string) $r['order_by_json']),
				'object_types' => $this->decodeJsonList((string) $r['object_types_json']),
				'total_count' => (int) $r['total_count'],
				'sampled_count' => (int) $r['sampled_count'],
				'slow_count' => (int) $r['slow_count'],
				'total_duration_ms' => (float) $r['total_duration_ms'],
				'max_duration_ms' => (float) $r['max_duration_ms'],
			];
		}

		return $out;
	}

	/** @return list<mixed> */
	private function decodeJsonList(string $raw): array
	{
		try {
			$decoded = json_decode($raw, true, 16, \JSON_THROW_ON_ERROR);
		} catch (\JsonException) {
			return [];
		}

		return is_array($decoded) && array_is_list($decoded) ? $decoded : [];
	}
}
