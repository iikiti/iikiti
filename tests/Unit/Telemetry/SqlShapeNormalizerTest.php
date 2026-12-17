<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Telemetry;

use iikiti\Extension\Telemetry\Query\SqlShapeNormalizer;
use PHPUnit\Framework\TestCase;

final class SqlShapeNormalizerTest extends TestCase
{
	private SqlShapeNormalizer $normalizer;

	protected function setUp(): void
	{
		$this->normalizer = new SqlShapeNormalizer();
	}

	public function testNormalizesSelectWithAliasesObjectLookupAndStripsLiterals(): void
	{
		$sql = <<<'SQL'
				-- sensitive comment: user@example.com
				SELECT t0.id, t0.title
				FROM "public"."object_lookup" t0
				INNER JOIN "public"."object_properties" t1 ON t1.object_id = t0.id
				WHERE t0.site_id = 42
				  AND t0.object_type = 'page'
				  AND t1.name = 'secret@example.com'
				  AND t0.created_date >= '2026-01-01'
				  AND t1.value LIKE 'prefix%'
				GROUP BY t0.site_id, t0.object_type
				ORDER BY t0.created_date DESC
			SQL;

		$shape = $this->normalizer->normalize($sql, ['page', 'user', 'site']);
		self::assertNotNull($shape);
		self::assertSame('SELECT', $shape->operation);
		self::assertSame('objects', $shape->primaryTable);
		self::assertSame(['object_properties', 'objects'], $shape->tables);
		self::assertSame(['page'], $shape->objectTypes);

		$encoded = json_encode($shape->toArray(), \JSON_THROW_ON_ERROR);
		self::assertStringNotContainsString('secret@example.com', $encoded);
		self::assertStringNotContainsString('user@example.com', $encoded);
		self::assertStringNotContainsString('2026-01-01', $encoded);
		self::assertStringNotContainsString('42', $encoded);

		self::assertContains(['table' => 'objects', 'column' => 'site_id', 'op' => SqlShapeNormalizer::OP_EQ], $shape->wherePredicates);
		self::assertContains(['table' => 'objects', 'column' => 'created_date', 'op' => SqlShapeNormalizer::OP_GTE], $shape->wherePredicates);
		self::assertContains(['table' => 'object_properties', 'column' => 'value', 'op' => SqlShapeNormalizer::OP_LIKE_PREFIX], $shape->wherePredicates);
		self::assertSame([
			['left_table' => 'object_properties', 'left_column' => 'object_id', 'right_table' => 'objects', 'right_column' => 'id'],
		], $shape->joinPredicates);
		self::assertSame([
			['table' => 'objects', 'column' => 'site_id'],
			['table' => 'objects', 'column' => 'object_type'],
		], $shape->groupBy);
		self::assertSame([
			['table' => 'objects', 'column' => 'created_date', 'dir' => 'DESC'],
		], $shape->orderBy);
	}

	public function testHandlesWithRecursiveCteAndExcludesVirtualCteNames(): void
	{
		$sql = <<<'SQL'
				WITH RECURSIVE page_tree AS (
					SELECT p.id, p.site_id, p.parent_id
					FROM object_lookup p
					WHERE p.site_id = 7 AND p.object_type = 'page'
					UNION ALL
					SELECT c.id, c.site_id, c.parent_id
					FROM object_lookup c
					JOIN page_tree pt ON pt.id = c.parent_id
				)
				SELECT pt.id, COUNT(*)
				FROM page_tree pt
				WHERE pt.site_id = 7
				GROUP BY pt.id
			SQL;

		$shape = $this->normalizer->normalize($sql, ['page']);
		self::assertNotNull($shape);
		self::assertSame('SELECT', $shape->operation);
		self::assertSame(['objects'], $shape->tables);
		self::assertNotContains('page_tree', $shape->tables);
		self::assertSame(['page'], $shape->objectTypes);

		// Virtual CTE predicate `pt.site_id` and `GROUP BY pt.id` must NOT leak virtual CTE name.
		foreach ($shape->wherePredicates as $pred) {
			self::assertNotSame('page_tree', $pred['table']);
		}
		self::assertSame([], $shape->groupBy);
	}

	public function testRejectsWithInsertAndSelfExcludedTables(): void
	{
		self::assertNull($this->normalizer->normalize('WITH src AS (SELECT id FROM objects) INSERT INTO audit_logs SELECT * FROM src'));
		self::assertNull($this->normalizer->normalize('INSERT INTO objects (id) VALUES (1)'));
		self::assertNull($this->normalizer->normalize('BEGIN'));
		self::assertNull($this->normalizer->normalize('SELECT * FROM telemetry_query_pattern_rollups WHERE bucket_date >= ?'));
		self::assertNull($this->normalizer->normalize('WITH t AS (SELECT * FROM telemetry_daily_rollups) SELECT * FROM t'));
		self::assertNull($this->normalizer->normalize('SELECT * FROM pg_stat_user_indexes'));
	}

	public function testDropsUnregisteredObjectTypeAndClassifiesParameterizedLike(): void
	{
		$sql = "SELECT id FROM object_lookup WHERE object_type = 'secret_user_input' AND title ILIKE ?";
		$shape = $this->normalizer->normalize($sql, ['page', 'user']);
		self::assertNotNull($shape);
		self::assertSame([], $shape->objectTypes);
		self::assertContains(['table' => 'objects', 'column' => 'title', 'op' => SqlShapeNormalizer::OP_LIKE], $shape->wherePredicates);
	}

	public function testExtractsExactOperatorsFunctionsAndOrderByNulls(): void
	{
		$sql = <<<'SQL'
				SELECT t0.id
				FROM objects t0
				WHERE LOWER(t0.email) = 'alice@example.com'
				  AND DATE_TRUNC('day', t0.created_date) >= '2026-01-01'
				  AND COALESCE(t0.status, 'draft') != 'archived'
				  AND t0.score < 100
				  AND t0.rank > 5
				  AND t0.id NOT IN (1, 2, 3)
				GROUP BY DATE_TRUNC('day', t0.created_date)
				ORDER BY LOWER(t0.title) ASC NULLS FIRST, t0.created_date DESC NULLS LAST
			SQL;

		$shape = $this->normalizer->normalize($sql);
		self::assertNotNull($shape);

		$encoded = json_encode($shape->toArray(), \JSON_THROW_ON_ERROR);
		self::assertStringNotContainsString('alice@example.com', $encoded);
		self::assertStringNotContainsString('archived', $encoded);

		self::assertContains(['table' => 'objects', 'column' => 'email', 'op' => SqlShapeNormalizer::OP_EQ, 'func' => 'lower'], $shape->wherePredicates);
		self::assertContains(['table' => 'objects', 'column' => 'created_date', 'op' => SqlShapeNormalizer::OP_GTE, 'func' => 'date_trunc'], $shape->wherePredicates);
		self::assertContains(['table' => 'objects', 'column' => 'status', 'op' => SqlShapeNormalizer::OP_NEQ, 'func' => 'coalesce'], $shape->wherePredicates);
		self::assertContains(['table' => 'objects', 'column' => 'score', 'op' => SqlShapeNormalizer::OP_LT], $shape->wherePredicates);
		self::assertContains(['table' => 'objects', 'column' => 'rank', 'op' => SqlShapeNormalizer::OP_GT], $shape->wherePredicates);
		self::assertContains(['table' => 'objects', 'column' => 'id', 'op' => SqlShapeNormalizer::OP_NOT_IN], $shape->wherePredicates);
		self::assertSame([
			['table' => 'objects', 'column' => 'created_date', 'func' => 'date_trunc'],
		], $shape->groupBy);
		self::assertSame([
			['table' => 'objects', 'column' => 'title', 'dir' => 'ASC', 'func' => 'lower', 'nulls' => 'FIRST'],
			['table' => 'objects', 'column' => 'created_date', 'dir' => 'DESC', 'nulls' => 'LAST'],
		], $shape->orderBy);
	}

	public function testHandlesCommentsInsideQuotesEscapeStringsDollarQuotesAndLengthCap(): void
	{
		// Comment markers inside string literals must NOT corrupt quote balancing or drop subsequent predicates.
		$sql = "SELECT id FROM objects WHERE slug = 'https://example.com/--secret/*not-comment*/' AND site_id = 5 AND title = E'O\\'Brien -- still literal' AND body = \$tag\$secret -- value\$tag\$";
		$shape = $this->normalizer->normalize($sql);
		self::assertNotNull($shape);
		$encoded = json_encode($shape->toArray(), \JSON_THROW_ON_ERROR);
		self::assertStringNotContainsString('secret', $encoded);
		self::assertStringNotContainsString('Brien', $encoded);
		self::assertContains(['table' => 'objects', 'column' => 'site_id', 'op' => SqlShapeNormalizer::OP_EQ], $shape->wherePredicates);
		self::assertContains(['table' => 'objects', 'column' => 'body', 'op' => SqlShapeNormalizer::OP_EQ], $shape->wherePredicates);

		// Oversized SQL > 64 KiB rejected immediately.
		self::assertNull($this->normalizer->normalize('SELECT id FROM objects WHERE slug = '.str_repeat('a', 70000)));
	}

	public function testExcludesSystemSchemasAndHandlesExtractWindowAndSubqueries(): void
	{
		self::assertNull($this->normalizer->normalize('SELECT table_name FROM information_schema.tables WHERE table_schema = ?'));
		self::assertNull($this->normalizer->normalize('SELECT relname FROM pg_catalog.pg_class WHERE relkind = ?'));

		// EXTRACT(EPOCH FROM created_date) must not treat `created_date` as a table; OVER(ORDER BY ...) must not hijack outer ORDER BY.
		$sql = 'SELECT id, ROW_NUMBER() OVER (ORDER BY title DESC) FROM objects WHERE EXTRACT(EPOCH FROM created_date) > 100 AND payload @> ? AND meta #> ? AND deleted_at IS NULL AND updated_at IS NOT NULL ORDER BY id ASC';
		$shape = $this->normalizer->normalize($sql);
		self::assertNotNull($shape);
		self::assertSame(['objects'], $shape->tables);
		self::assertContains(['table' => 'objects', 'column' => 'payload', 'op' => SqlShapeNormalizer::OP_JSONB_CONTAINS], $shape->wherePredicates);
		self::assertContains(['table' => 'objects', 'column' => 'meta', 'op' => SqlShapeNormalizer::OP_JSONB_PATH], $shape->wherePredicates);
		self::assertContains(['table' => 'objects', 'column' => 'deleted_at', 'op' => SqlShapeNormalizer::OP_IS_NULL], $shape->wherePredicates);
		self::assertContains(['table' => 'objects', 'column' => 'updated_at', 'op' => SqlShapeNormalizer::OP_IS_NOT_NULL], $shape->wherePredicates);
		self::assertSame([['table' => 'objects', 'column' => 'id', 'dir' => 'ASC']], $shape->orderBy);
	}
}
