<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Integration;

use iikiti\CMS\Query\Table\TableExportPolicy;
use iikiti\CMS\Query\Table\TableRegistry;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

final class TelemetrySecurityAndRoutingTest extends WebTestCase
{
	public function testAdminTelemetryRoutesDenyUnauthenticatedRequests(): void
	{
		$client = static::createClient();

		foreach ([
			['GET', '/api/admin/telemetry/status'],
			['GET', '/api/admin/telemetry/settings'],
			['PUT', '/api/admin/telemetry/settings'],
			['GET', '/api/admin/telemetry/report-preview'],
		] as [$method, $uri]) {
			$client->request($method, $uri);
			$status = $client->getResponse()->getStatusCode();
			self::assertContains($status, [Response::HTTP_UNAUTHORIZED, Response::HTTP_FORBIDDEN, Response::HTTP_NOT_FOUND], sprintf('%s %s returned %d', $method, $uri, $status));
		}
	}

	public function testTelemetryDailyRollupsIsRegisteredAndExcludedFromSiteTransfer(): void
	{
		self::bootKernel();
		/** @var TableRegistry $registry */
		$registry = self::getContainer()->get(TableRegistry::class);
		$def = $registry->get('telemetry_daily_rollups');

		self::assertSame('iikiti-telemetry', $def->owner);
		self::assertSame(TableExportPolicy::EXCLUDED, $def->exportPolicy);
	}

	public function testTelemetryCommandsAreRegistered(): void
	{
		$kernel = self::bootKernel();
		$app = new Application($kernel);

		self::assertTrue($app->has('iikiti:telemetry:check'));
		self::assertTrue($app->has('iikiti:telemetry:report'));
	}
}
