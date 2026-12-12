<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Maintenance;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Doctrine\SitePartitionManager;
use iikiti\CMS\Maintenance\Diagnostics\OpsHealthAggregator;
use iikiti\CMS\Maintenance\Diagnostics\OpsHealthAlert;
use iikiti\CMS\Maintenance\Diagnostics\OpsHealthAlertProviderInterface;
use iikiti\CMS\Maintenance\Diagnostics\PartitionCoverageInspector;
use iikiti\CMS\Maintenance\Dlq\DlqPayloadRedactor;
use iikiti\CMS\Maintenance\Dlq\MessengerDlqService;
use iikiti\CMS\Maintenance\Health\HealthProbeService;
use iikiti\CMS\Maintenance\Mode\MaintenanceStateStore;
use iikiti\CMS\Repository\Object\ApplicationRepository;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\CMS\Service\ObjectPartitionMaintenance;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

final class OpsHealthAggregatorTest extends TestCase
{
	public function testIsolatesFailingProviderAndSortsAlertsBySeverity(): void
	{
		$connection = self::createStub(Connection::class);
		$connection->method('fetchOne')->willReturn(1);

		$probes = new HealthProbeService($connection, new ArrayAdapter(), sys_get_temp_dir());
		$store = new MaintenanceStateStore(
			self::createStub(EntityManagerInterface::class),
			self::createStub(ApplicationRepository::class),
			self::createStub(SiteRepository::class),
		);
		$dlq = new MessengerDlqService(new InMemoryTransport(), self::createStub(MessageBusInterface::class), new DlqPayloadRedactor());

		$tableNames = new DatabaseTableNameResolver($connection);
		$partitions = new PartitionCoverageInspector(
			$connection,
			$tableNames,
			self::createStub(SiteRepository::class),
			new ObjectPartitionMaintenance(new SitePartitionManager($connection, $tableNames), self::createStub(SiteRepository::class)),
		);

		$goodProvider = new class implements OpsHealthAlertProviderInterface {
			public function getProviderKey(): string
			{
				return 'test.good';
			}

			public function collect(int $windowDays, \DateTimeImmutable $now): iterable
			{
				yield new OpsHealthAlert('warn:1', 'api_key', OpsHealthAlert::SEVERITY_WARNING, 'Warn', 'Soon', 'api_token');
			}
		};

		$badProvider = new class implements OpsHealthAlertProviderInterface {
			public function getProviderKey(): string
			{
				return 'test.broken';
			}

			public function collect(int $windowDays, \DateTimeImmutable $now): iterable
			{
				throw new \RuntimeException('Provider crashed');
			}
		};

		$aggregator = new OpsHealthAggregator($probes, $store, $dlq, $partitions, [$goodProvider, $badProvider]);
		$report = $aggregator->aggregate(999); // clamped to 365

		self::assertSame(365, $report['windowDays']);
		self::assertIsArray($report['alerts']);
		self::assertCount(2, $report['alerts']);
		self::assertSame(OpsHealthAlert::SEVERITY_CRITICAL, $report['alerts'][0]['severity']);
		self::assertSame('provider_error:test.broken', $report['alerts'][0]['id']);
		self::assertSame(OpsHealthAlert::SEVERITY_WARNING, $report['alerts'][1]['severity']);
	}
}
