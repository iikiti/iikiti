<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Maintenance;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Maintenance\Health\HealthProbeService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpFoundation\Request;

final class HealthProbeServiceTest extends TestCase
{
	public function testLivenessDoesNotTouchDatabase(): void
	{
		$connection = $this->createMock(Connection::class);
		$connection->expects(self::never())->method('fetchOne');

		$service = new HealthProbeService($connection, new ArrayAdapter(), sys_get_temp_dir());

		self::assertSame(['status' => 'ok'], $service->liveness());
	}

	public function testReadinessReturnsOkAndVerboseBreakdown(): void
	{
		$connection = self::createStub(Connection::class);
		$connection->method('fetchOne')->willReturn(1);

		$service = new HealthProbeService($connection, new ArrayAdapter(), sys_get_temp_dir(), 'secret-probe-token', ['203.0.113.0/24']);

		$minimal = $service->readiness(verbose: false);
		self::assertTrue($minimal['healthy']);
		self::assertSame(['status' => 'ok'], $minimal['payload']);

		$verbose = $service->readiness(verbose: true);
		self::assertTrue($verbose['healthy']);
		self::assertArrayHasKey('checks', $verbose['payload']);
		self::assertSame('ok', $verbose['payload']['checks']['database']['status']);
		self::assertSame('ok', $verbose['payload']['checks']['cache']['status']);
		self::assertSame('ok', $verbose['payload']['checks']['storage']['status']);

		$authorizedByToken = Request::create('/readyz?verbose=1', 'GET', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer secret-probe-token']);
		self::assertTrue($service->isVerboseAuthorized($authorizedByToken));

		$authorizedByIp = Request::create('/readyz?verbose=1', 'GET', [], [], [], ['REMOTE_ADDR' => '203.0.113.42']);
		self::assertTrue($service->isVerboseAuthorized($authorizedByIp));

		$unauthorized = Request::create('/readyz?verbose=1', 'GET', [], [], [], ['REMOTE_ADDR' => '198.51.100.1']);
		self::assertFalse($service->isVerboseAuthorized($unauthorized));
	}

	public function testReadinessReturnsUnavailableWhenDatabaseFails(): void
	{
		$connection = self::createStub(Connection::class);
		$connection->method('fetchOne')->willThrowException(new \RuntimeException('DB down'));

		$service = new HealthProbeService($connection, new ArrayAdapter(), sys_get_temp_dir());
		$result = $service->readiness(verbose: true);

		self::assertFalse($result['healthy']);
		self::assertSame('unavailable', $result['payload']['status']);
		self::assertSame('unavailable', $result['payload']['checks']['database']['status']);
	}
}
