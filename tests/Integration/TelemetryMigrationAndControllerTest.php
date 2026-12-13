<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Integration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Tests\Support\ContainerServiceTrait;
use iikiti\Extension\Telemetry\Api\TelemetryAdminApi;
use iikiti\Extension\Telemetry\Config\TelemetryConfig;
use iikiti\Extension\Telemetry\Controller\TelemetryAdminApiController;
use iikiti\Extension\Telemetry\Migrations\Version20261205120000;
use iikiti\Extension\Telemetry\Otel\ExporterFactory;
use iikiti\Extension\Telemetry\Otel\Instruments;
use iikiti\Extension\Telemetry\Otel\MeterProviderFactory;
use iikiti\Extension\Telemetry\Report\AnonymousReportBuilder;
use iikiti\Extension\Telemetry\Repository\TelemetrySettingsRepository;
use iikiti\Extension\Telemetry\Rollup\RollupBuffer;
use iikiti\Extension\Telemetry\Rollup\TelemetrySettingsManager;
use iikiti\Extension\Telemetry\Sanitizer\AttributeSanitizer;
use iikiti\Extension\Telemetry\TelemetryGate;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class TelemetryMigrationAndControllerTest extends KernelTestCase
{
	use ContainerServiceTrait;

	public function testMigrationUpDownUpAndRollupBufferUpsertAgainstPostgres(): void
	{
		self::bootKernel();
		require_once dirname(__DIR__, 2).'/plugins/iikiti-telemetry/migrations/Version20261205120000.php';
		$connection = self::getService(Connection::class);
		$connection->beginTransaction();
		try {
			$migration = new Version20261205120000($connection, new NullLogger());
			$schema = new Schema();

			$migration->up($schema);
			foreach ($migration->getSql() as $query) {
				$connection->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
			}

			$migration2 = new Version20261205120000($connection, new NullLogger());
			$migration2->down($schema);
			foreach ($migration2->getSql() as $query) {
				$connection->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
			}

			$migration3 = new Version20261205120000($connection, new NullLogger());
			$migration3->up($schema);
			foreach ($migration3->getSql() as $query) {
				$connection->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
			}

			$cache = new ArrayAdapter();
			$item = $cache->getItem('iikiti_telemetry.anon_report_enabled');
			$item->set(true);
			$cache->save($item);

			$manager = new TelemetrySettingsManager('api', self::createStub(TelemetrySettingsRepository::class), null, $cache);
			$tableResolver = self::getService(DatabaseTableNameResolver::class);
			$buffer = new RollupBuffer('api', $manager, $connection, new MockClock('2026-12-05 12:00:00'), $tableResolver);
			$buffer->increment('http_requests', 15.0);
			$buffer->flush();
			$buffer->increment('http_requests', 80.0);
			$buffer->flush();

			$row = $connection->fetchAssociative(
				sprintf('SELECT total_count, b_50ms, b_100ms FROM %s WHERE metric_key = :k', $tableResolver->resolve('telemetry_daily_rollups')),
				['k' => 'http_requests'],
			);
			self::assertNotFalse($row);
			self::assertSame(2, (int) $row['total_count']);
			self::assertSame(1, (int) $row['b_50ms']);
			self::assertSame(1, (int) $row['b_100ms']);
		} finally {
			if ($connection->isTransactionActive()) {
				$connection->rollBack();
			}
		}
	}

	public function testControllerRejectsInvalidJsonListsAndUnknownKeys(): void
	{
		$config = new TelemetryConfig(enabled: false);
		$manager = new TelemetrySettingsManager('api');
		$api = new TelemetryAdminApi(
			new TelemetryGate($config, 'consumer'),
			$config,
			new Instruments(new MeterProviderFactory(new ExporterFactory($config))),
			$manager,
			new AnonymousReportBuilder($manager, new AttributeSanitizer()),
		);
		$admin = self::createStub(\iikiti\CMS\Entity\Object\User::class);
		$admin->method('getGlobalRoles')->willReturn([new \iikiti\CMS\Enum\EnumCase('SUPER_ADMIN', 'ROLE_SUPER_ADMIN')]);
		$security = self::createStub(\Symfony\Bundle\SecurityBundle\Security::class);
		$security->method('getUser')->willReturn($admin);
		$policy = new \iikiti\CMS\Security\SiteAccessPolicy(
			self::createStub(\iikiti\CMS\Repository\Object\SiteRepository::class),
			new \Symfony\Component\Security\Core\Role\RoleHierarchy(['ROLE_SUPER_ADMIN' => ['ROLE_ADMIN']]),
		);
		$controller = new TelemetryAdminApiController($api, $policy, $security);

		self::assertSame(Response::HTTP_OK, $controller->status()->getStatusCode());
		self::assertSame(Response::HTTP_OK, $controller->getSettings()->getStatusCode());
		self::assertSame(Response::HTTP_OK, $controller->reportPreview()->getStatusCode());

		self::assertSame(Response::HTTP_BAD_REQUEST, $controller->updateSettings(Request::create('/x', 'PUT', [], [], [], [], '{bad'))->getStatusCode());
		self::assertSame(Response::HTTP_BAD_REQUEST, $controller->updateSettings(Request::create('/x', 'PUT', [], [], [], [], '[]'))->getStatusCode());
		self::assertSame(Response::HTTP_BAD_REQUEST, $controller->updateSettings(Request::create('/x', 'PUT', [], [], [], [], '{"unknown":true}'))->getStatusCode());
		self::assertSame(Response::HTTP_BAD_REQUEST, $controller->updateSettings(Request::create('/x', 'PUT', [], [], [], [], '{"report_cadence":"hourly"}'))->getStatusCode());
	}
}
