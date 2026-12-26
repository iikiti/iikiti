<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Search\Strategy;

use iikiti\CMS\Search\Service\SearchParams;
use iikiti\CMS\Search\Strategy\PostgreSQL\PostgreSQLSearchSqlHelper;
use PHPUnit\Framework\TestCase;

final class PostgreSQLSearchSqlHelperSectionAccessTest extends TestCase
{
	public function testDefaultApplySectionAccessTrueEmitsSectionAccessClauses(): void
	{
		$helper = new PostgreSQLSearchSqlHelper();
		$params = new SearchParams()->withAssetAccess(
			siteId: 1,
			includePrivate: false,
			includeAllSites: false,
			allowedTypes: ['page', 'uploadeddigitalasset'],
			viewerAuthenticated: false,
			viewerIsSiteAdmin: false,
			viewerGroupIds: [],
			siteDefaultAccessMode: 'public',
			siteDefaultGroupIds: [],
		);

		self::assertTrue($params->applySectionAccess);

		$boundParams = [];
		$sql = $helper->buildSecurityAndFilterClause($params, 'indexed', 'public', $boundParams);

		self::assertStringContainsString('section_effective_access', $sql);
		self::assertArrayHasKey('sec_viewer_auth', $boundParams);
		self::assertArrayHasKey('asset_site_id', $boundParams);
		self::assertArrayHasKey('include_private_assets', $boundParams);
		self::assertFalse($boundParams['include_private_assets']);
	}

	public function testApplySectionAccessFalseSkipsSectionAccessButKeepsSiteAndAssetPrivacy(): void
	{
		$helper = new PostgreSQLSearchSqlHelper();
		$params = new SearchParams()->withAssetAccess(
			siteId: 7,
			includePrivate: false,
			includeAllSites: false,
			allowedTypes: ['page', 'product', 'uploadeddigitalasset'],
			viewerAuthenticated: false,
			viewerIsSiteAdmin: false,
			viewerGroupIds: [],
			siteDefaultAccessMode: 'public',
			siteDefaultGroupIds: [],
			applySectionAccess: false,
		);

		self::assertFalse($params->applySectionAccess);

		$boundParams = [];
		$sql = $helper->buildSecurityAndFilterClause($params, 'indexed', 'public', $boundParams);

		self::assertStringNotContainsString('section_effective_access', $sql);
		self::assertArrayNotHasKey('sec_viewer_auth', $boundParams);
		self::assertStringContainsString('digital_asset_site_grants', $sql);
		self::assertStringContainsString('site_object.site_id = :asset_site_id', $sql);
		self::assertStringContainsString('NOT IN (', $sql);
		self::assertSame(7, $boundParams['asset_site_id']);
		self::assertFalse($boundParams['include_private_assets']);
	}
}
