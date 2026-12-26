<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Search\Merchandising;

use iikiti\CMS\Search\Merchandising\SearchMerchandisingPlan;
use iikiti\CMS\Search\Service\SearchParams;
use iikiti\CMS\Search\Strategy\PostgreSQL\PostgreSQLSearchSqlHelper;
use PHPUnit\Framework\TestCase;

final class PostgreSQLSearchSqlHelperMerchandisingTest extends TestCase
{
	private PostgreSQLSearchSqlHelper $helper;

	protected function setUp(): void
	{
		$this->helper = new PostgreSQLSearchSqlHelper();
	}

	public function testBuildsParameterizedSynonymTsQueryExpression(): void
	{
		$plan = new SearchMerchandisingPlan(
			originalQuery: 'laptop tablet',
			effectiveQuery: 'laptop tablet',
			synonymTokenGroups: [
				['laptop', 'notebook'],
				['tablet', 'galaxy tab'],
			],
		);
		$params = new SearchParams(merchandisingPlan: $plan);
		$bound = [];

		$expr = $this->helper->buildTsQueryExpression($params, 'english', $bound);

		self::assertStringContainsString("PLAINTO_TSQUERY('english', :merch_syn_g0_a0)", $expr);
		self::assertStringContainsString("PHRASETO_TSQUERY('english', :merch_syn_g1_a1)", $expr);
		self::assertStringContainsString(' && ', $expr);
		self::assertStringContainsString(' || ', $expr);
		self::assertSame('laptop', $bound['merch_syn_g0_a0']);
		self::assertSame('notebook', $bound['merch_syn_g0_a1']);
		self::assertSame('tablet', $bound['merch_syn_g1_a0']);
		self::assertSame('galaxy tab', $bound['merch_syn_g1_a1']);
		self::assertArrayNotHasKey('query', $bound);
	}

	public function testBuildsBoostMultiplierWithExplicitExpressions(): void
	{
		$plan = new SearchMerchandisingPlan(
			originalQuery: 'x',
			effectiveQuery: 'x',
			boostMultipliers: [
				'page:10' => 2.5,
				'product:20' => 0.4,
			],
		);
		$params = new SearchParams(merchandisingPlan: $plan);
		$bound = [];

		$expr = $this->helper->buildBoostMultiplierExpression(
			$params,
			'COALESCE(l.object_type, s.object_type)',
			'COALESCE(l.object_id, s.object_id)',
			$bound,
		);

		self::assertStringContainsString('CASE WHEN lower(COALESCE(l.object_type, s.object_type)) = :merch_b_t_0', $expr);
		self::assertStringContainsString('ELSE 1.0 END', $expr);
		self::assertSame('page', $bound['merch_b_t_0']);
		self::assertSame(10, $bound['merch_b_id_0']);
		self::assertSame('2.500000', $bound['merch_b_w_0']);
	}

	public function testExcludesHiddenAndPinnedTargetsInSecurityClause(): void
	{
		$params = new SearchParams(
			assetSiteId: 1,
			merchandisingExcludedTargets: [
				['objectType' => 'page', 'objectId' => 42],
			],
		);
		$bound = [];

		$sql = $this->helper->buildSecurityAndFilterClause($params, 'indexed', '', $bound);

		self::assertStringContainsString('NOT ((lower(indexed.object_type) = :merch_ex_t_0 AND indexed.object_id = :merch_ex_id_0))', $sql);
		self::assertSame('page', $bound['merch_ex_t_0']);
		self::assertSame(42, $bound['merch_ex_id_0']);
	}
}
