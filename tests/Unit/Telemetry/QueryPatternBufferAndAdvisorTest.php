<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Telemetry;

use iikiti\Extension\Telemetry\Index\IndexAdvisor;
use iikiti\Extension\Telemetry\Index\PostgresIndexInspector;
use iikiti\Extension\Telemetry\Index\SchemaOwnerResolver;
use iikiti\Extension\Telemetry\Query\QueryPatternBuffer;
use iikiti\Extension\Telemetry\Query\SqlShapeNormalizer;
use PHPUnit\Framework\TestCase;

final class QueryPatternBufferAndAdvisorTest extends TestCase
{
	public function testBufferAppliesSamplingWeightsConsistently(): void
	{
		$buffer = new QueryPatternBuffer(new SqlShapeNormalizer());
		$sql = 'SELECT id FROM objects WHERE site_id = 1';

		// Sampled normal query with weight 20
		$buffer->record($sql, 12.5, false, 20);
		// Slow query with weight 1
		$buffer->record($sql, 120.0, true, 1);

		$entries = array_values($buffer->drain());
		self::assertCount(1, $entries);
		$entry = $entries[0];

		self::assertSame(21, $entry['total_count']);
		self::assertSame(2, $entry['sampled_count']);
		self::assertSame(1, $entry['slow_count']);
		self::assertSame(370.0, $entry['total_duration_ms']); // 12.5*20 + 120*1
		self::assertSame(120.0, $entry['max_duration_ms']);
		self::assertSame(20, $entry['b50']);
		self::assertSame(1, $entry['b250']);
		self::assertSame([], $buffer->getBuffered());
	}

	public function testAdvisorEvaluatesGroupByCoverageAndAdvisoryDdl(): void
	{
		$advisor = new IndexAdvisor(new PostgresIndexInspector(null), new SchemaOwnerResolver());

		$where = [
			['table' => 'orders', 'column' => 'site_id', 'op' => SqlShapeNormalizer::OP_EQ],
		];
		$groupBy = [
			['table' => 'orders', 'column' => 'status'],
		];

		$indexes = [
			[
				'index_name' => 'idx_orders_site_status',
				'table_name' => 'orders',
				'access_method' => 'btree',
				'is_unique' => false,
				'is_primary' => false,
				'is_valid' => true,
				'is_partial' => false,
				'predicate' => null,
				'key_columns' => ['site_id', 'status'],
				'include_columns' => [],
				'idx_scan' => 100,
				'idx_tup_read' => 500,
				'idx_tup_fetch' => 500,
				'size_bytes' => 16384,
			],
		];

		$covered = $advisor->evaluateCoverage('orders', $where, $groupBy, [], [], $indexes);
		self::assertSame('covered', $covered['status']);
		self::assertSame(['idx_orders_site_status'], $covered['matching_indexes']);

		$uncovered = $advisor->evaluateCoverage('orders', $where, $groupBy, [], [], []);
		self::assertSame('uncovered', $uncovered['status']);

		$ddl = $advisor->buildAdvisoryDdl('public', 'orders', false, $where, $groupBy, [], []);
		self::assertNotNull($ddl);
		self::assertSame(['site_id', 'status'], $ddl['columns']);
		self::assertStringContainsString('CREATE INDEX CONCURRENTLY', $ddl['ddl']);
		self::assertNull($ddl['note']);

		$objWhere = [['table' => 'objects', 'column' => 'site_id', 'op' => SqlShapeNormalizer::OP_EQ]];
		$partDdl = $advisor->buildAdvisoryDdl('public', 'objects', true, $objWhere, [], [], ['page']);
		self::assertNotNull($partDdl);
		self::assertStringNotContainsString('CONCURRENTLY', $partDdl['ddl']);
		self::assertStringContainsString("WHERE object_type = 'page'", $partDdl['ddl']);
		self::assertNotNull($partDdl['note']);

		// Function-wrapped predicate is not covered by plain column index and suggests expression index DDL.
		$funcWhere = [['table' => 'orders', 'column' => 'email', 'op' => SqlShapeNormalizer::OP_EQ, 'func' => 'lower']];
		$funcCov = $advisor->evaluateCoverage('orders', $funcWhere, [], [], [], $indexes);
		self::assertSame('uncovered', $funcCov['status']);
		$funcDdl = $advisor->buildAdvisoryDdl('public', 'orders', false, $funcWhere, [], [], []);
		self::assertNotNull($funcDdl);
		self::assertStringContainsString('(lower(email))', $funcDdl['ddl']);

		// Mixed B-tree + JSONB @> downgrades single B-tree index match to partially_covered.
		$mixedWhere = [
			['table' => 'orders', 'column' => 'site_id', 'op' => SqlShapeNormalizer::OP_EQ],
			['table' => 'orders', 'column' => 'payload', 'op' => SqlShapeNormalizer::OP_JSONB_CONTAINS],
		];
		$mixedCov = $advisor->evaluateCoverage('orders', $mixedWhere, [], [], [], $indexes);
		self::assertSame('partially_covered', $mixedCov['status']);

		// Invalid identifiers in DDL fail closed (return null).
		self::assertNull($advisor->buildAdvisoryDdl('public; DROP TABLE x', 'orders', false, $where, [], [], []));
		self::assertNull($advisor->buildAdvisoryDdl('public', 'orders; --', false, $where, [], [], []));

		// Partial objects index strips redundant object_type from key columns.
		$objTypeWhere = [
			['table' => 'objects', 'column' => 'site_id', 'op' => SqlShapeNormalizer::OP_EQ],
			['table' => 'objects', 'column' => 'object_type', 'op' => SqlShapeNormalizer::OP_EQ],
		];
		$partialObjDdl = $advisor->buildAdvisoryDdl('public', 'objects', true, $objTypeWhere, [], [], ['page']);
		self::assertNotNull($partialObjDdl);
		self::assertSame(['site_id'], $partialObjDdl['columns']);
		self::assertStringContainsString("ON public.objects (site_id) WHERE object_type = 'page';", $partialObjDdl['ddl']);
	}
}
