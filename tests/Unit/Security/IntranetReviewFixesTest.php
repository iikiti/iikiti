<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Security;

use iikiti\CMS\Audit\AuditLogExporter;
use iikiti\CMS\Search\Service\SearchParams;
use iikiti\CMS\Search\Strategy\PostgreSQL\PostgreSQLSearchSqlHelper;
use iikiti\CMS\Security\IntranetLocalLoginListener;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

final class IntranetReviewFixesTest extends TestCase
{
	public function testSearchSqlHelperHasNoUnusedBoundParameters(): void
	{
		$helper = new PostgreSQLSearchSqlHelper();
		$params = (new SearchParams())->withAssetAccess(
			siteId: 1,
			includePrivate: false,
			includeAllSites: false,
			allowedTypes: ['page'],
			viewerAuthenticated: false,
			viewerIsSiteAdmin: false,
			viewerGroupIds: [],
			siteDefaultAccessMode: 'authenticated',
			siteDefaultGroupIds: [],
		);

		$boundParams = [];
		$sql = $helper->buildSecurityAndFilterClause($params, 'indexed', 'public', $boundParams);

		foreach (array_keys($boundParams) as $paramName) {
			self::assertStringContainsString(':'.$paramName, $sql, sprintf('Bound parameter :%s must be referenced in SQL.', $paramName));
		}
	}

	public function testAuditLogExporterSanitizesExpandedSensitiveQueryParams(): void
	{
		$uri = '/api/public/assets/abc?access_token=tok1&X-Amz-Signature=sig1&SAMLResponse=xml1&page=3';
		$sanitized = AuditLogExporter::sanitizeRequestUri($uri);

		self::assertNotNull($sanitized);
		self::assertStringNotContainsString('tok1', $sanitized);
		self::assertStringNotContainsString('sig1', $sanitized);
		self::assertStringNotContainsString('xml1', $sanitized);
		self::assertStringContainsString('page=3', $sanitized);
	}

	public function testIntranetLocalLoginListenerRunsAfterPasswordVerification(): void
	{
		$ref = new \ReflectionClass(IntranetLocalLoginListener::class);
		$attrs = $ref->getAttributes(AsEventListener::class);
		self::assertNotEmpty($attrs);
		/** @var AsEventListener $listener */
		$listener = $attrs[0]->newInstance();
		self::assertLessThan(0, $listener->priority, 'IntranetLocalLoginListener must run after CheckCredentialsListener (priority 0).');
	}
}
