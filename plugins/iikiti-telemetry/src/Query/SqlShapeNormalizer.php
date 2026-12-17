<?php

declare(strict_types=1);

namespace iikiti\Extension\Telemetry\Query;

/**
 * Pure, stateless SQL shape extractor for PostgreSQL/Doctrine queries.
 *
 * Extracts only structural metadata (operation, physical tables, WHERE/JOIN/GROUP BY/ORDER BY
 * columns, functions, and exact operators, plus whitelisted DbObject discriminator values).
 * All literal values, bind parameters, and SQL comments are stripped via a single-pass
 * quote-aware O(N) lexer so zero PII enters storage.
 */
final class SqlShapeNormalizer
{
	public const int MAX_SQL_LENGTH = 65536;

	public const string OP_EQ = 'EQ';
	public const string OP_NEQ = 'NEQ';
	public const string OP_IN = 'IN';
	public const string OP_NOT_IN = 'NOT_IN';
	public const string OP_LT = 'LT';
	public const string OP_LTE = 'LTE';
	public const string OP_GT = 'GT';
	public const string OP_GTE = 'GTE';
	public const string OP_BETWEEN = 'BETWEEN';
	public const string OP_LIKE = 'LIKE';
	public const string OP_NOT_LIKE = 'NOT_LIKE';
	public const string OP_LIKE_PREFIX = 'LIKE_PREFIX';
	public const string OP_LIKE_CONTAINS = 'LIKE_CONTAINS';
	public const string OP_IS_NULL = 'IS_NULL';
	public const string OP_IS_NOT_NULL = 'IS_NOT_NULL';
	public const string OP_JSONB_CONTAINS = 'JSONB_CONTAINS';
	public const string OP_JSONB_PATH = 'JSONB_PATH';
	public const string OP_OTHER = 'OTHER';

	private const string IDENT_PATTERN = '/^[a-z][a-z0-9_]{0,62}$/';
	private const string FUNC_PATTERN = '/^[a-z][a-z0-9_]{0,31}$/';

	/** @var array<string,true> */
	private const array SQL_KEYWORDS = [
		'select' => true, 'from' => true, 'where' => true, 'join' => true, 'inner' => true,
		'left' => true, 'right' => true, 'full' => true, 'outer' => true, 'cross' => true,
		'on' => true, 'using' => true, 'group' => true, 'order' => true, 'by' => true,
		'having' => true, 'limit' => true, 'offset' => true, 'fetch' => true, 'for' => true,
		'union' => true, 'intersect' => true, 'except' => true, 'and' => true, 'or' => true,
		'not' => true, 'in' => true, 'is' => true, 'null' => true, 'true' => true, 'false' => true,
		'as' => true, 'set' => true, 'values' => true, 'returning' => true, 'distinct' => true,
		'case' => true, 'when' => true, 'then' => true, 'else' => true, 'end' => true,
		'exists' => true, 'between' => true, 'like' => true, 'ilike' => true, 'similar' => true,
		'asc' => true, 'desc' => true, 'nulls' => true, 'first' => true, 'last' => true,
		'with' => true, 'recursive' => true, 'materialized' => true, 'only' => true,
		'lateral' => true, 'natural' => true, 'update' => true, 'delete' => true, 'insert' => true,
		'into' => true, 'default' => true, 'any' => true, 'all' => true, 'some' => true,
		'cast' => true, 'extract' => true, 'coalesce' => true, 'lower' => true, 'upper' => true,
		'count' => true, 'sum' => true, 'avg' => true, 'min' => true, 'max' => true,
	];

	/**
	 * @param list<string> $knownDiscriminators
	 */
	public function normalize(string $sql, array $knownDiscriminators = []): ?NormalizedQueryShape
	{
		if ('' === $sql || strlen($sql) > self::MAX_SQL_LENGTH) {
			return null;
		}

		// Strip comments in a single quote-aware pass so `--` or `/*` inside string literals never desyncs quotes.
		$commentFree = $this->stripCommentsQuoteAware($sql);
		$trimmed = ltrim($commentFree);
		if ('' === $trimmed) {
			return null;
		}

		// Fast-reject non-SELECT/UPDATE/DELETE/WITH statements.
		if (1 !== preg_match('/^(SELECT|UPDATE|DELETE|WITH)\b/i', $trimmed, $opMatch)) {
			return null;
		}

		$leading = strtoupper($opMatch[1]);
		$cteNames = [];
		$cteBodies = [];
		$mainSql = $trimmed;

		if ('WITH' === $leading) {
			$parsedWith = $this->extractCtes($trimmed);
			if (null === $parsedWith) {
				return null;
			}
			$cteNames = $parsedWith['cte_names'];
			$cteBodies = $parsedWith['cte_bodies'];
			$mainSql = ltrim($parsedWith['main_sql']);

			if (1 !== preg_match('/^(SELECT|UPDATE|DELETE)\b/i', $mainSql, $mainOpMatch)) {
				return null;
			}
			$operation = strtoupper($mainOpMatch[1]);
		} else {
			$operation = $leading;
		}

		$knownDiscMap = [];
		foreach ($knownDiscriminators as $disc) {
			$norm = strtolower(trim($disc));
			if ('' !== $norm && 1 === preg_match(self::IDENT_PATTERN, $norm)) {
				$knownDiscMap[$norm] = true;
			}
		}

		$allTables = [];
		$primaryTable = null;
		$wherePredicates = [];
		$joinPredicates = [];
		$groupBy = [];
		$orderBy = [];
		$objectTypes = [];

		$segments = [...$cteBodies, $mainSql];
		foreach ($segments as $index => $segmentSql) {
			$isMain = ($index === count($segments) - 1);
			$segmentResult = $this->analyzeSegment($segmentSql, $cteNames, $knownDiscMap);
			if (null === $segmentResult) {
				return null;
			}

			foreach ($segmentResult['tables'] as $tbl) {
				if ($this->isExcludedTable($tbl)) {
					return null;
				}
				$allTables[$tbl] = true;
				if ($isMain && null === $primaryTable) {
					$primaryTable = $tbl;
				}
			}

			foreach ($segmentResult['where'] as $pred) {
				$wherePredicates[] = $pred;
			}
			foreach ($segmentResult['joins'] as $join) {
				$joinPredicates[] = $join;
			}
			foreach ($segmentResult['group_by'] as $gb) {
				$groupBy[] = $gb;
			}
			foreach ($segmentResult['order_by'] as $ob) {
				$orderBy[] = $ob;
			}
			foreach ($segmentResult['object_types'] as $ot) {
				$objectTypes[$ot] = true;
			}
		}

		$tables = array_keys($allTables);
		if ([] === $tables) {
			return null;
		}
		sort($tables);
		$primaryTable ??= $tables[0];

		$whereDedup = $this->dedupeAndSortWhere($wherePredicates);
		$joinsDedup = $this->dedupeAndSortJoins($joinPredicates);
		$groupByDedup = $this->dedupePreserveOrderGroupBy($groupBy);
		$orderByDedup = $this->dedupePreserveOrderOrderBy($orderBy);
		$objectTypesList = array_keys($objectTypes);
		sort($objectTypesList);

		$canonical = [
			'operation' => $operation,
			'primary_table' => $primaryTable,
			'tables' => $tables,
			'where_predicates' => $whereDedup,
			'join_predicates' => $joinsDedup,
			'group_by' => $groupByDedup,
			'order_by' => $orderByDedup,
			'object_types' => $objectTypesList,
		];

		$hash = hash('sha256', (string) json_encode($canonical, \JSON_UNESCAPED_SLASHES));

		return new NormalizedQueryShape(
			shapeHash: $hash,
			operation: $operation,
			primaryTable: $primaryTable,
			tables: $tables,
			wherePredicates: $whereDedup,
			joinPredicates: $joinsDedup,
			groupBy: $groupByDedup,
			orderBy: $orderByDedup,
			objectTypes: $objectTypesList,
		);
	}

	/**
	 * @param array<string,true> $cteNames
	 * @param array<string,true> $knownDiscMap
	 *
	 * @return array{
	 *     tables:list<string>,
	 *     where:list<array{table:string,column:string,op:string,func?:string}>,
	 *     joins:list<array{left_table:string,left_column:string,right_table:string,right_column:string}>,
	 *     group_by:list<array{table:string,column:string,func?:string}>,
	 *     order_by:list<array{table:string,column:string,dir:string,nulls?:string,func?:string}>,
	 *     object_types:list<string>
	 * }|null
	 */
	private function analyzeSegment(string $rawSegment, array $cteNames, array $knownDiscMap): ?array
	{
		$inlineLikeOps = $this->detectInlineLikeOperators($rawSegment);
		$objectTypes = $this->detectWhitelistedObjectTypes($rawSegment, $knownDiscMap);

		$sanitized = $this->stripLiteralsQuoteAware($rawSegment);
		if (null === $sanitized) {
			return null;
		}

		$extracted = $this->extractTablesAndAliases($sanitized, $cteNames);
		if (null === $extracted) {
			return null;
		}
		[$tables, $aliasMap, $cteAliases] = $extracted;

		$singleTable = 1 === count($tables) && [] === $cteAliases ? $tables[0] : null;

		$joins = $this->extractJoinPredicates($sanitized, $aliasMap, $cteAliases);
		$whereClause = $this->extractClause($sanitized, 'WHERE', ['GROUP BY', 'HAVING', 'ORDER BY', 'LIMIT', 'OFFSET', 'FETCH', 'FOR', 'UNION', 'INTERSECT', 'EXCEPT', 'RETURNING']);
		$where = null !== $whereClause ?
			$this->extractWherePredicates($whereClause, $aliasMap, $cteAliases, $singleTable, $inlineLikeOps) :
			[];

		$groupByClause = $this->extractClause($sanitized, 'GROUP BY', ['HAVING', 'ORDER BY', 'LIMIT', 'OFFSET', 'FETCH', 'FOR', 'UNION', 'INTERSECT', 'EXCEPT', 'RETURNING']);
		$groupBy = null !== $groupByClause ?
			$this->extractGroupBy($groupByClause, $aliasMap, $cteAliases, $singleTable) :
			[];

		$orderByClause = $this->extractClause($sanitized, 'ORDER BY', ['LIMIT', 'OFFSET', 'FETCH', 'FOR', 'UNION', 'INTERSECT', 'EXCEPT', 'RETURNING']);
		$orderBy = null !== $orderByClause ?
			$this->extractOrderBy($orderByClause, $aliasMap, $cteAliases, $singleTable) :
			[];

		return [
			'tables' => $tables,
			'where' => $where,
			'joins' => $joins,
			'group_by' => $groupBy,
			'order_by' => $orderBy,
			'object_types' => $objectTypes,
		];
	}

	/**
	 * Single-pass O(N) quote-aware comment stripper.
	 * Preserves single-quoted, E'...', double-quoted, and $tag$...$tag$ strings verbatim
	 * while replacing `-- ...` and `/* ... *\/` outside quotes with spaces.
	 */
	private function stripCommentsQuoteAware(string $sql): string
	{
		$len = strlen($sql);
		$out = '';
		$i = 0;

		while ($i < $len) {
			$ch = $sql[$i];
			$next = $i + 1 < $len ? $sql[$i + 1] : '';

			// Line comment --
			if ('-' === $ch && '-' === $next) {
				$nl = strpos($sql, "\n", $i + 2);
				$out .= ' ';
				if (false === $nl) {
					break;
				}
				$i = $nl + 1;
				continue;
			}

			// Block comment /* ... */
			if ('/' === $ch && '*' === $next) {
				$end = strpos($sql, '*/', $i + 2);
				$out .= ' ';
				if (false === $end) {
					break;
				}
				$i = $end + 2;
				continue;
			}

			// PostgreSQL escape string E'...'
			if (('E' === $ch || 'e' === $ch) && "'" === $next && (0 === $i || (!ctype_alnum($sql[$i - 1]) && '_' !== $sql[$i - 1]))) {
				$start = $i;
				$i += 2;
				while ($i < $len) {
					if ('\\' === $sql[$i] && $i + 1 < $len) {
						$i += 2;
						continue;
					}
					if ("'" === $sql[$i]) {
						if ($i + 1 < $len && "'" === $sql[$i + 1]) {
							$i += 2;
							continue;
						}
						++$i;
						break;
					}
					++$i;
				}
				$out .= substr($sql, $start, $i - $start);
				continue;
			}

			// Standard single-quoted string '...'
			if ("'" === $ch) {
				$start = $i;
				++$i;
				while ($i < $len) {
					if ("'" === $sql[$i]) {
						if ($i + 1 < $len && "'" === $sql[$i + 1]) {
							$i += 2;
							continue;
						}
						++$i;
						break;
					}
					++$i;
				}
				$out .= substr($sql, $start, $i - $start);
				continue;
			}

			// Double-quoted identifier "..."
			if ('"' === $ch) {
				$start = $i;
				++$i;
				while ($i < $len) {
					if ('"' === $sql[$i]) {
						if ($i + 1 < $len && '"' === $sql[$i + 1]) {
							$i += 2;
							continue;
						}
						++$i;
						break;
					}
					++$i;
				}
				$out .= substr($sql, $start, $i - $start);
				continue;
			}

			// Dollar-quoted string $tag$...$tag$
			if ('$' === $ch && 1 === preg_match('/\G(\$[a-zA-Z0-9_]*\$)/', $sql, $dm, 0, $i)) {
				$tag = $dm[1];
				$tagLen = strlen($tag);
				$end = strpos($sql, $tag, $i + $tagLen);
				if (false !== $end) {
					$out .= substr($sql, $i, ($end + $tagLen) - $i);
					$i = $end + $tagLen;
					continue;
				}
			}

			$out .= $ch;
			++$i;
		}

		return $out;
	}

	/**
	 * Single-pass O(N) quote-aware literal stripper.
	 * Replaces '...', E'...', $tag$...$tag$, and standalone numeric literals with `?`.
	 * Returns null (fail closed) on unclosed strings or PCRE failure.
	 */
	private function stripLiteralsQuoteAware(string $sql): ?string
	{
		$len = strlen($sql);
		$out = '';
		$i = 0;

		while ($i < $len) {
			$ch = $sql[$i];
			$next = $i + 1 < $len ? $sql[$i + 1] : '';

			// PostgreSQL escape string E'...'
			if (('E' === $ch || 'e' === $ch) && "'" === $next && (0 === $i || (!ctype_alnum($sql[$i - 1]) && '_' !== $sql[$i - 1]))) {
				$i += 2;
				$closed = false;
				while ($i < $len) {
					if ('\\' === $sql[$i] && $i + 1 < $len) {
						$i += 2;
						continue;
					}
					if ("'" === $sql[$i]) {
						if ($i + 1 < $len && "'" === $sql[$i + 1]) {
							$i += 2;
							continue;
						}
						++$i;
						$closed = true;
						break;
					}
					++$i;
				}
				if (!$closed) {
					return null;
				}
				$out .= '?';
				continue;
			}

			// Standard single-quoted string '...'
			if ("'" === $ch) {
				++$i;
				$closed = false;
				while ($i < $len) {
					if ("'" === $sql[$i]) {
						if ($i + 1 < $len && "'" === $sql[$i + 1]) {
							$i += 2;
							continue;
						}
						++$i;
						$closed = true;
						break;
					}
					++$i;
				}
				if (!$closed) {
					return null;
				}
				$out .= '?';
				continue;
			}

			// Double-quoted identifier "..."
			if ('"' === $ch) {
				$start = $i;
				++$i;
				while ($i < $len) {
					if ('"' === $sql[$i]) {
						if ($i + 1 < $len && '"' === $sql[$i + 1]) {
							$i += 2;
							continue;
						}
						++$i;
						break;
					}
					++$i;
				}
				$out .= substr($sql, $start, $i - $start);
				continue;
			}

			// Dollar-quoted string $tag$...$tag$
			if ('$' === $ch && 1 === preg_match('/\G(\$[a-zA-Z0-9_]*\$)/', $sql, $dm, 0, $i)) {
				$tag = $dm[1];
				$tagLen = strlen($tag);
				$end = strpos($sql, $tag, $i + $tagLen);
				if (false === $end) {
					return null;
				}
				$out .= '?';
				$i = $end + $tagLen;
				continue;
			}

			$out .= $ch;
			++$i;
		}

		// Strip standalone numeric literals (fail closed on PCRE error).
		$replaced = preg_replace('/(?<![a-zA-Z0-9_])-?\d+(?:\.\d+)?(?![a-zA-Z0-9_])/', '?', $out);
		if (null === $replaced) {
			return null;
		}

		return $replaced;
	}

	/**
	 * Parses `WITH [RECURSIVE] name [(cols)] AS [NOT] MATERIALIZED (body), ... <main_sql>`.
	 *
	 * @return array{cte_names:array<string,true>,cte_bodies:list<string>,main_sql:string}|null
	 */
	private function extractCtes(string $sql): ?array
	{
		$len = strlen($sql);

		if (1 !== preg_match('/^WITH\s+(?:RECURSIVE\s+)?/i', $sql, $m)) {
			return null;
		}
		$pos = strlen($m[0]);

		$cteNames = [];
		$cteBodies = [];

		while ($pos < $len) {
			if (1 !== preg_match('/\G\s*"?([a-zA-Z_][a-zA-Z0-9_]*)"?\s*(?:\([^)]*\)\s*)?AS\s+(?:(?:NOT\s+)?MATERIALIZED\s+)?\(/i', $sql, $cm, 0, $pos)) {
				return null;
			}
			$cteName = strtolower($cm[1]);
			$cteNames[$cteName] = true;

			$openParenPos = $pos + strlen($cm[0]) - 1;
			$closeParenPos = $this->findMatchingParen($sql, $openParenPos);
			if (null === $closeParenPos) {
				return null;
			}

			$body = substr($sql, $openParenPos + 1, $closeParenPos - $openParenPos - 1);
			$cteBodies[] = trim($body);

			$pos = $closeParenPos + 1;
			while ($pos < $len && ctype_space($sql[$pos])) {
				++$pos;
			}

			if ($pos < $len && ',' === $sql[$pos]) {
				++$pos;
				continue;
			}

			break;
		}

		$mainSql = substr($sql, $pos);
		if ('' === trim($mainSql)) {
			return null;
		}

		return [
			'cte_names' => $cteNames,
			'cte_bodies' => $cteBodies,
			'main_sql' => $mainSql,
		];
	}

	private function findMatchingParen(string $sql, int $openPos): ?int
	{
		$len = strlen($sql);
		$depth = 0;
		$inSingleQuote = false;
		$inDoubleQuote = false;

		for ($i = $openPos; $i < $len; ++$i) {
			$ch = $sql[$i];
			if ($inSingleQuote) {
				if ("'" === $ch) {
					if ($i + 1 < $len && "'" === $sql[$i + 1]) {
						++$i;
						continue;
					}
					$inSingleQuote = false;
				}
				continue;
			}
			if ($inDoubleQuote) {
				if ('"' === $ch) {
					if ($i + 1 < $len && '"' === $sql[$i + 1]) {
						++$i;
						continue;
					}
					$inDoubleQuote = false;
				}
				continue;
			}

			if ("'" === $ch) {
				$inSingleQuote = true;
			} elseif ('"' === $ch) {
				$inDoubleQuote = true;
			} elseif ('(' === $ch) {
				++$depth;
			} elseif (')' === $ch) {
				--$depth;
				if (0 === $depth) {
					return $i;
				}
			}
		}

		return null;
	}

	/**
	 * Detects inline LIKE/ILIKE literal patterns before literals are stripped.
	 * Keyed by `alias.col` (when aliased) and `col` (fallback) to avoid cross-table collisions.
	 *
	 * @return array<string,string>
	 */
	private function detectInlineLikeOperators(string $sql): array
	{
		$map = [];
		$pattern = '/(?:"?([a-zA-Z_][a-zA-Z0-9_]*)"?\.)?"?([a-zA-Z_][a-zA-Z0-9_]*)"?\s+(?:NOT\s+)?I?LIKE\s+\'([^\']*)\'/i';
		if (preg_match_all($pattern, $sql, $matches, \PREG_SET_ORDER)) {
			foreach ($matches as $m) {
				$alias = '' !== $m[1] ? strtolower($m[1]) : null;
				$col = strtolower($m[2]);
				$lit = $m[3];
				$op = null;
				if (str_starts_with($lit, '%')) {
					$op = self::OP_LIKE_CONTAINS;
				} elseif (str_ends_with($lit, '%')) {
					$op = self::OP_LIKE_PREFIX;
				}
				if (null !== $op) {
					if (null !== $alias) {
						$map[$alias.'.'.$col] = $op;
					} else {
						$map[$col] = $op;
					}
				}
			}
		}

		return $map;
	}

	/**
	 * Extracts whitelisted DbObject discriminator values from `object_type = '...'` or `object_type IN (...)`.
	 *
	 * @param array<string,true> $knownDiscMap
	 *
	 * @return list<string>
	 */
	private function detectWhitelistedObjectTypes(string $sql, array $knownDiscMap): array
	{
		if ([] === $knownDiscMap) {
			return [];
		}

		$found = [];
		if (preg_match_all('/(?:"?[a-zA-Z_][a-zA-Z0-9_]*"?\.)?"?object_type"?\s*=\s*\'([a-zA-Z0-9_]+)\'/i', $sql, $eqMatches)) {
			foreach ($eqMatches[1] as $val) {
				$lower = strtolower($val);
				if (isset($knownDiscMap[$lower])) {
					$found[$lower] = true;
				}
			}
		}

		if (preg_match_all('/(?:"?[a-zA-Z_][a-zA-Z0-9_]*"?\.)?"?object_type"?\s+IN\s*\(([^)]+)\)/i', $sql, $inMatches)) {
			foreach ($inMatches[1] as $list) {
				if (preg_match_all('/\'([a-zA-Z0-9_]+)\'/', $list, $vals)) {
					foreach ($vals[1] as $val) {
						$lower = strtolower($val);
						if (isset($knownDiscMap[$lower])) {
							$found[$lower] = true;
						}
					}
				}
			}
		}

		return array_keys($found);
	}

	/**
	 * Extracts physical tables and aliases at parenthesis depth 0 (ignoring `EXTRACT(... FROM ...)`
	 * and subquery clauses). Returns null if an excluded system schema (`information_schema`, `pg_catalog`)
	 * is referenced.
	 *
	 * @param array<string,true> $cteNames
	 *
	 * @return array{0:list<string>,1:array<string,string>,2:array<string,true>}|null
	 */
	private function extractTablesAndAliases(string $sql, array $cteNames): ?array
	{
		$tables = [];
		$aliasMap = [];
		$cteAliases = $cteNames;

		$depthZero = $this->maskParenthesizedGroups($sql);
		$pattern = '/\b(?:FROM|JOIN|UPDATE|DELETE\s+FROM)\s+(?:ONLY\s+)?(?:"?([a-zA-Z_][a-zA-Z0-9_]*)"?\.)?"?([a-zA-Z_][a-zA-Z0-9_]*)"?(?:\s+(?:AS\s+)?(?!"?(?:ON|WHERE|JOIN|INNER|LEFT|RIGHT|FULL|CROSS|GROUP|ORDER|HAVING|LIMIT|OFFSET|SET|USING|UNION|INTERSECT|EXCEPT|RETURNING)\b)"?([a-zA-Z_][a-zA-Z0-9_]*)"?)?/i';

		if (preg_match_all($pattern, $depthZero, $matches, \PREG_SET_ORDER)) {
			foreach ($matches as $m) {
				$schema = '' !== $m[1] ? strtolower($m[1]) : '';
				if ('information_schema' === $schema || 'pg_catalog' === $schema) {
					return null;
				}

				$rawTable = strtolower($m[2]);
				if (isset(self::SQL_KEYWORDS[$rawTable])) {
					continue;
				}
				$alias = isset($m[3]) && '' !== $m[3] ? strtolower($m[3]) : null;
				if (null !== $alias && isset(self::SQL_KEYWORDS[$alias])) {
					$alias = null;
				}

				if (isset($cteNames[$rawTable])) {
					if (null !== $alias) {
						$cteAliases[$alias] = true;
					}
					continue;
				}

				$normalizedTable = $this->normalizeTableName($rawTable);
				if (1 !== preg_match(self::IDENT_PATTERN, $normalizedTable)) {
					continue;
				}

				if (!in_array($normalizedTable, $tables, true)) {
					$tables[] = $normalizedTable;
				}
				$aliasMap[$rawTable] = $normalizedTable;
				$aliasMap[$normalizedTable] = $normalizedTable;
				if (null !== $alias) {
					$aliasMap[$alias] = $normalizedTable;
				}
			}
		}

		return [$tables, $aliasMap, $cteAliases];
	}

	/**
	 * Replaces content inside `(...)` with spaces so depth-0 keyword matching never hits
	 * `EXTRACT(EPOCH FROM col)`, `OVER (ORDER BY ...)`, or `FROM (SELECT ... WHERE ...)`.
	 */
	private function maskParenthesizedGroups(string $sql): string
	{
		$len = strlen($sql);
		$out = $sql;
		$depth = 0;
		for ($i = 0; $i < $len; ++$i) {
			$ch = $sql[$i];
			if ('(' === $ch) {
				++$depth;
				$out[$i] = ' ';
			} elseif (')' === $ch) {
				$depth = max(0, $depth - 1);
				$out[$i] = ' ';
			} elseif ($depth > 0) {
				$out[$i] = ' ';
			}
		}

		return $out;
	}

	private function normalizeTableName(string $table): string
	{
		return 'object_lookup' === $table ? 'objects' : $table;
	}

	private function isExcludedTable(string $table): bool
	{
		return str_starts_with($table, 'telemetry_') ||
			str_starts_with($table, 'pg_') ||
			'information_schema' === $table ||
			'doctrine_migration_versions' === $table;
	}

	/**
	 * @param array<string,string> $aliasMap
	 * @param array<string,true>   $cteAliases
	 *
	 * @return list<array{left_table:string,left_column:string,right_table:string,right_column:string}>
	 */
	private function extractJoinPredicates(string $sql, array $aliasMap, array $cteAliases): array
	{
		$joins = [];
		$pattern = '/\bON\s+([^;]+?)(?=\b(?:INNER|LEFT|RIGHT|FULL|CROSS|JOIN|WHERE|GROUP\s+BY|HAVING|ORDER\s+BY|LIMIT|OFFSET|UNION|INTERSECT|EXCEPT|RETURNING)\b|$)/i';
		if (!preg_match_all($pattern, $sql, $onMatches)) {
			return [];
		}

		$eqPattern = '/"?([a-zA-Z_][a-zA-Z0-9_]*)"?\."?([a-zA-Z_][a-zA-Z0-9_]*)"?\s*=\s*"?([a-zA-Z_][a-zA-Z0-9_]*)"?\."?([a-zA-Z_][a-zA-Z0-9_]*)"?/';
		foreach ($onMatches[1] as $onClause) {
			if (!preg_match_all($eqPattern, $onClause, $eqs, \PREG_SET_ORDER)) {
				continue;
			}
			foreach ($eqs as $eq) {
				$leftAlias = strtolower($eq[1]);
				$leftCol = strtolower($eq[2]);
				$rightAlias = strtolower($eq[3]);
				$rightCol = strtolower($eq[4]);

				if (isset($cteAliases[$leftAlias]) || isset($cteAliases[$rightAlias])) {
					continue;
				}
				$leftTable = $aliasMap[$leftAlias] ?? null;
				$rightTable = $aliasMap[$rightAlias] ?? null;
				if (null === $leftTable || null === $rightTable) {
					continue;
				}
				if (1 !== preg_match(self::IDENT_PATTERN, $leftCol) || 1 !== preg_match(self::IDENT_PATTERN, $rightCol)) {
					continue;
				}

				if ($leftTable > $rightTable || ($leftTable === $rightTable && $leftCol > $rightCol)) {
					[$leftTable, $rightTable] = [$rightTable, $leftTable];
					[$leftCol, $rightCol] = [$rightCol, $leftCol];
				}

				$joins[] = [
					'left_table' => $leftTable,
					'left_column' => $leftCol,
					'right_table' => $rightTable,
					'right_column' => $rightCol,
				];
			}
		}

		return $joins;
	}

	/**
	 * Extracts a top-level (parenthesis depth 0) SQL clause in O(N) time without `substr()` copying.
	 *
	 * @param list<string> $stopKeywords
	 */
	private function extractClause(string $sql, string $startKeyword, array $stopKeywords): ?string
	{
		$masked = $this->maskParenthesizedGroups($sql);
		$startRegex = '/\b'.str_replace(' ', '\s+', preg_quote($startKeyword, '/')).'\b/i';
		if (1 !== preg_match($startRegex, $masked, $m, \PREG_OFFSET_CAPTURE)) {
			return null;
		}

		$startPos = $m[0][1] + strlen($m[0][0]);
		$stopParts = array_map(
			static fn (string $kw): string => str_replace(' ', '\s+', preg_quote($kw, '/')),
			$stopKeywords,
		);
		$stopRegex = '/\G(?:'.implode('|', $stopParts).')\b/i';

		$len = strlen($sql);
		$depth = 0;
		for ($i = $startPos; $i < $len; ++$i) {
			$ch = $sql[$i];
			if ('(' === $ch) {
				++$depth;
			} elseif (')' === $ch) {
				$depth = max(0, $depth - 1);
			} elseif (0 === $depth && ctype_alpha($ch) && ($i === $startPos || (!ctype_alnum($sql[$i - 1]) && '_' !== $sql[$i - 1]))) {
				if (1 === preg_match($stopRegex, $sql, $sm, 0, $i)) {
					return trim(substr($sql, $startPos, $i - $startPos));
				}
			}
		}

		return trim(substr($sql, $startPos));
	}

	/**
	 * @param array<string,string> $aliasMap
	 * @param array<string,true>   $cteAliases
	 * @param array<string,string> $inlineLikeOps
	 *
	 * @return list<array{table:string,column:string,op:string,func?:string}>
	 */
	private function extractWherePredicates(
		string $whereClause,
		array $aliasMap,
		array $cteAliases,
		?string $singleTable,
		array $inlineLikeOps,
	): array {
		$predicates = [];
		$opRegex = '(IS\s+NOT\s+NULL|IS\s+NULL|NOT\s+IN\b|IN\b|BETWEEN\b|NOT\s+I?LIKE\b|I?LIKE\b|@>|#>>|#>-?|->>|->|!=|<>|<=|>=|<|>|=)';

		// 1. Function-wrapped column predicates
		$funcPattern = '/\b([a-zA-Z_][a-zA-Z0-9_]*)\s*\(([^()]{1,120})\)\s*'.$opRegex.'/i';
		if (preg_match_all($funcPattern, $whereClause, $funcMatches, \PREG_SET_ORDER)) {
			foreach ($funcMatches as $m) {
				$func = strtolower($m[1]);
				if (1 !== preg_match(self::FUNC_PATTERN, $func) || in_array($func, ['and', 'or', 'not', 'in', 'exists', 'any', 'all', 'some', 'case', 'when'], true)) {
					continue;
				}
				$resolved = $this->extractColumnFromArgs($m[2], $aliasMap, $cteAliases, $singleTable);
				if (null === $resolved) {
					continue;
				}
				$op = $this->classifyOperator($m[3], $resolved['alias'], $resolved['column'], $inlineLikeOps);
				$predicates[] = [
					'table' => $resolved['table'],
					'column' => $resolved['column'],
					'op' => $op,
					'func' => $func,
				];
			}
		}

		// 2. Bare column predicates
		$pattern = '/(?<![a-zA-Z0-9_])(?:"?([a-zA-Z_][a-zA-Z0-9_]*)"?\.)?"?([a-zA-Z_][a-zA-Z0-9_]*)"?\s*'.$opRegex.'/i';
		if (preg_match_all($pattern, $whereClause, $matches, \PREG_SET_ORDER)) {
			foreach ($matches as $m) {
				$rawAlias = '' !== $m[1] ? strtolower($m[1]) : null;
				$col = strtolower($m[2]);

				if (isset(self::SQL_KEYWORDS[$col]) || 1 !== preg_match(self::IDENT_PATTERN, $col)) {
					continue;
				}

				$table = $this->resolveTable($rawAlias, $aliasMap, $cteAliases, $singleTable);
				if (null === $table) {
					continue;
				}

				$predicates[] = [
					'table' => $table,
					'column' => $col,
					'op' => $this->classifyOperator($m[3], $rawAlias, $col, $inlineLikeOps),
				];
			}
		}

		return $predicates;
	}

	/**
	 * @param array<string,string> $inlineLikeOps
	 */
	private function classifyOperator(string $rawOpInput, ?string $alias, string $col, array $inlineLikeOps): string
	{
		$rawOp = strtoupper(preg_replace('/\s+/', ' ', trim($rawOpInput)) ?? trim($rawOpInput));

		return match (true) {
			'=' === $rawOp => self::OP_EQ,
			'!=' === $rawOp || '<>' === $rawOp => self::OP_NEQ,
			'IN' === $rawOp => self::OP_IN,
			'NOT IN' === $rawOp => self::OP_NOT_IN,
			'<' === $rawOp => self::OP_LT,
			'<=' === $rawOp => self::OP_LTE,
			'>' === $rawOp => self::OP_GT,
			'>=' === $rawOp => self::OP_GTE,
			'BETWEEN' === $rawOp => self::OP_BETWEEN,
			'IS NULL' === $rawOp => self::OP_IS_NULL,
			'IS NOT NULL' === $rawOp => self::OP_IS_NOT_NULL,
			'@>' === $rawOp => self::OP_JSONB_CONTAINS,
			in_array($rawOp, ['->', '->>', '#>', '#>>'], true) => self::OP_JSONB_PATH,
			str_starts_with($rawOp, 'NOT ') && str_contains($rawOp, 'LIKE') => self::OP_NOT_LIKE,
			str_contains($rawOp, 'LIKE') => (null !== $alias ? ($inlineLikeOps[$alias.'.'.$col] ?? null) : null) ?? ($inlineLikeOps[$col] ?? self::OP_LIKE),
			default => self::OP_OTHER,
		};
	}

	/**
	 * Extracts the first resolvable physical column reference from a function argument list.
	 *
	 * @param array<string,string> $aliasMap
	 * @param array<string,true>   $cteAliases
	 *
	 * @return array{table:string,column:string,alias:?string}|null
	 */
	private function extractColumnFromArgs(string $args, array $aliasMap, array $cteAliases, ?string $singleTable): ?array
	{
		foreach (explode(',', $args) as $arg) {
			$trimmed = trim($arg);
			if ('' === $trimmed || '?' === $trimmed) {
				continue;
			}
			$trimmed = preg_replace('/\s+AS\s+[a-zA-Z0-9_\s]+$/i', '', $trimmed) ?? $trimmed;
			$trimmed = preg_replace('/::[a-zA-Z0-9_\[\]]+$/', '', $trimmed) ?? $trimmed;
			$trimmed = trim($trimmed);

			if (1 !== preg_match('/^(?:"?([a-zA-Z_][a-zA-Z0-9_]*)"?\.)?"?([a-zA-Z_][a-zA-Z0-9_]*)"?$/', $trimmed, $m)) {
				continue;
			}
			$rawAlias = '' !== $m[1] ? strtolower($m[1]) : null;
			$col = strtolower($m[2]);
			if (isset(self::SQL_KEYWORDS[$col]) || 1 !== preg_match(self::IDENT_PATTERN, $col)) {
				continue;
			}
			$table = $this->resolveTable($rawAlias, $aliasMap, $cteAliases, $singleTable);
			if (null !== $table) {
				return ['table' => $table, 'column' => $col, 'alias' => $rawAlias];
			}
		}

		return null;
	}

	/**
	 * @param array<string,string> $aliasMap
	 * @param array<string,true>   $cteAliases
	 *
	 * @return list<array{table:string,column:string,func?:string}>
	 */
	private function extractGroupBy(string $clause, array $aliasMap, array $cteAliases, ?string $singleTable): array
	{
		$result = [];
		foreach ($this->splitTopLevelComma($clause) as $part) {
			$item = trim($part);
			if ('' === $item || '?' === $item || ctype_digit($item)) {
				continue;
			}
			if (1 === preg_match('/^([a-zA-Z_][a-zA-Z0-9_]*)\s*\(([^()]{1,120})\)$/', $item, $fm)) {
				$func = strtolower($fm[1]);
				if (1 === preg_match(self::FUNC_PATTERN, $func)) {
					$resolved = $this->extractColumnFromArgs($fm[2], $aliasMap, $cteAliases, $singleTable);
					if (null !== $resolved) {
						$result[] = ['table' => $resolved['table'], 'column' => $resolved['column'], 'func' => $func];
					}
				}
				continue;
			}
			if (1 !== preg_match('/^(?:"?([a-zA-Z_][a-zA-Z0-9_]*)"?\.)?"?([a-zA-Z_][a-zA-Z0-9_]*)"?$/', $item, $m)) {
				continue;
			}
			$rawAlias = '' !== $m[1] ? strtolower($m[1]) : null;
			$col = strtolower($m[2]);
			if (isset(self::SQL_KEYWORDS[$col]) || 1 !== preg_match(self::IDENT_PATTERN, $col)) {
				continue;
			}
			$table = $this->resolveTable($rawAlias, $aliasMap, $cteAliases, $singleTable);
			if (null === $table) {
				continue;
			}
			$result[] = ['table' => $table, 'column' => $col];
		}

		return $result;
	}

	/**
	 * @param array<string,string> $aliasMap
	 * @param array<string,true>   $cteAliases
	 *
	 * @return list<array{table:string,column:string,dir:string,nulls?:string,func?:string}>
	 */
	private function extractOrderBy(string $clause, array $aliasMap, array $cteAliases, ?string $singleTable): array
	{
		$result = [];
		foreach ($this->splitTopLevelComma($clause) as $part) {
			$item = trim($part);
			if ('' === $item || '?' === $item || ctype_digit($item)) {
				continue;
			}

			$nulls = null;
			if (1 === preg_match('/\s+NULLS\s+(FIRST|LAST)$/i', $item, $nm)) {
				$nulls = strtoupper($nm[1]);
				$item = trim(substr($item, 0, -strlen($nm[0])));
			}

			$dir = 'ASC';
			if (1 === preg_match('/\s+(ASC|DESC)$/i', $item, $dm)) {
				$dir = strtoupper($dm[1]);
				$item = trim(substr($item, 0, -strlen($dm[0])));
			}

			if (1 === preg_match('/^([a-zA-Z_][a-zA-Z0-9_]*)\s*\(([^()]{1,120})\)$/', $item, $fm)) {
				$func = strtolower($fm[1]);
				if (1 === preg_match(self::FUNC_PATTERN, $func)) {
					$resolved = $this->extractColumnFromArgs($fm[2], $aliasMap, $cteAliases, $singleTable);
					if (null !== $resolved) {
						$entry = ['table' => $resolved['table'], 'column' => $resolved['column'], 'dir' => $dir, 'func' => $func];
						if (null !== $nulls) {
							$entry['nulls'] = $nulls;
						}
						$result[] = $entry;
					}
				}
				continue;
			}

			if (1 !== preg_match('/^(?:"?([a-zA-Z_][a-zA-Z0-9_]*)"?\.)?"?([a-zA-Z_][a-zA-Z0-9_]*)"?$/', $item, $m)) {
				continue;
			}
			$rawAlias = '' !== $m[1] ? strtolower($m[1]) : null;
			$col = strtolower($m[2]);
			if (isset(self::SQL_KEYWORDS[$col]) || 1 !== preg_match(self::IDENT_PATTERN, $col)) {
				continue;
			}
			$table = $this->resolveTable($rawAlias, $aliasMap, $cteAliases, $singleTable);
			if (null === $table) {
				continue;
			}
			$entry = ['table' => $table, 'column' => $col, 'dir' => $dir];
			if (null !== $nulls) {
				$entry['nulls'] = $nulls;
			}
			$result[] = $entry;
		}

		return $result;
	}

	/** @return list<string> */
	private function splitTopLevelComma(string $clause): array
	{
		$parts = [];
		$current = '';
		$depth = 0;
		$len = strlen($clause);
		for ($i = 0; $i < $len; ++$i) {
			$ch = $clause[$i];
			if ('(' === $ch) {
				++$depth;
			} elseif (')' === $ch) {
				$depth = max(0, $depth - 1);
			} elseif (',' === $ch && 0 === $depth) {
				$parts[] = $current;
				$current = '';
				continue;
			}
			$current .= $ch;
		}
		if ('' !== trim($current)) {
			$parts[] = $current;
		}

		return $parts;
	}

	/**
	 * @param array<string,string> $aliasMap
	 * @param array<string,true>   $cteAliases
	 */
	private function resolveTable(?string $rawAlias, array $aliasMap, array $cteAliases, ?string $singleTable): ?string
	{
		if (null !== $rawAlias) {
			if (isset($cteAliases[$rawAlias])) {
				return null;
			}

			return $aliasMap[$rawAlias] ?? null;
		}

		return $singleTable;
	}

	/**
	 * @param list<array{table:string,column:string,op:string,func?:string}> $items
	 *
	 * @return list<array{table:string,column:string,op:string,func?:string}>
	 */
	private function dedupeAndSortWhere(array $items): array
	{
		$byKey = [];
		foreach ($items as $item) {
			$key = $item['table'].'.'.$item['column'].':'.($item['func'] ?? '').':'.$item['op'];
			$byKey[$key] = $item;
		}
		ksort($byKey);

		return array_values($byKey);
	}

	/**
	 * @param list<array{left_table:string,left_column:string,right_table:string,right_column:string}> $items
	 *
	 * @return list<array{left_table:string,left_column:string,right_table:string,right_column:string}>
	 */
	private function dedupeAndSortJoins(array $items): array
	{
		$byKey = [];
		foreach ($items as $item) {
			$key = $item['left_table'].'.'.$item['left_column'].'='.$item['right_table'].'.'.$item['right_column'];
			$byKey[$key] = $item;
		}
		ksort($byKey);

		return array_values($byKey);
	}

	/**
	 * @param list<array{table:string,column:string,func?:string}> $items
	 *
	 * @return list<array{table:string,column:string,func?:string}>
	 */
	private function dedupePreserveOrderGroupBy(array $items): array
	{
		$seen = [];
		$out = [];
		foreach ($items as $item) {
			$key = $item['table'].'.'.$item['column'].':'.($item['func'] ?? '');
			if (!isset($seen[$key])) {
				$seen[$key] = true;
				$out[] = $item;
			}
		}

		return $out;
	}

	/**
	 * @param list<array{table:string,column:string,dir:string,nulls?:string,func?:string}> $items
	 *
	 * @return list<array{table:string,column:string,dir:string,nulls?:string,func?:string}>
	 */
	private function dedupePreserveOrderOrderBy(array $items): array
	{
		$seen = [];
		$out = [];
		foreach ($items as $item) {
			$key = $item['table'].'.'.$item['column'].':'.($item['func'] ?? '').':'.$item['dir'].':'.($item['nulls'] ?? '');
			if (!isset($seen[$key])) {
				$seen[$key] = true;
				$out[] = $item;
			}
		}

		return $out;
	}
}
