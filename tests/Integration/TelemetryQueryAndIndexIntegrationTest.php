<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Integration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Tests\Support\ContainerServiceTrait;
use iikiti\Extension\Telemetry\Config\TelemetryConfig;
use iikiti\Extension\Telemetry\Doctrine\QueryTelemetryRuntimeState;
use iikiti\Extension\Telemetry\Index\PostgresIndexInspector;
use iikiti\Extension\Telemetry\Migrations\Version20261217120000;
use iikiti\Extension\Telemetry\Query\QueryPatternBuffer;
use iikiti\Extension\Telemetry\Query\QueryPatternFlusher;
use iikiti\Extension\Telemetry\Query\SqlShapeNormalizer;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;

final class TelemetryQueryAndIndexIntegrationTest extends KernelTestCase
{
	use ContainerServiceTrait;

	public function testMigrationUpDownUpFlusherAndPartitionAwareIndexInspector(): void
	{
		self::bootKernel();
		require_once dirname(__DIR__, 2).'/plugins/iikiti-telemetry/migrations/Version20261217120000.php';
		$connection = self::getService(Connection::class);
		$tableResolver = self::getService(DatabaseTableNameResolver::class);

		$connection->beginTransaction();
		try {
			$schema = new Schema();
			foreach (['up', 'down', 'up'] as $dir) {
				$migration = new Version20261217120000($connection, new NullLogger());
				if ('up' === $dir) {
					$migration->up($schema);
				} else {
					$migration->down($schema);
				}
				foreach ($migration->getSql() as $query) {
					$connection->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
				}
			}

			$buffer = new QueryPatternBuffer(new SqlShapeNormalizer());
			$state = new QueryTelemetryRuntimeState();
			$flusher = new QueryPatternFlusher(
				'api',
				$buffer,
				$state,
				new TelemetryConfig(),
				$connection,
				new MockClock('2026-12-17 12:00:00'),
				$tableResolver,
			);

			$sql = "SELECT id FROM object_lookup WHERE site_id = 1 AND object_type = 'page' GROUP BY id ORDER BY created_date DESC";
			$buffer->record($sql, 18.0, false, 10, ['page']);
			$flusher->flush();
			$buffer->record($sql, 65.0, true, 1, ['page']);
			$flusher->flush();

			$row = $connection->fetchAssociative(
				sprintf('SELECT primary_table, total_count, sampled_count, slow_count, total_duration_ms, max_duration_ms, b_50ms, b_100ms, group_by_json::text, order_by_json::text, object_types_json::text FROM %s WHERE bucket_date = :d AND primary_table = :t', $tableResolver->resolve('telemetry_query_pattern_rollups')),
				['d' => '2026-12-17', 't' => 'objects'],
			);
			self::assertNotFalse($row);
			self::assertSame(11, (int) $row['total_count']);
			self::assertSame(2, (int) $row['sampled_count']);
			self::assertSame(1, (int) $row['slow_count']);
			self::assertSame(245.0, (float) $row['total_duration_ms']);
			self::assertSame(65.0, (float) $row['max_duration_ms']);
			self::assertSame(10, (int) $row['b_50ms']);
			self::assertSame(1, (int) $row['b_100ms']);
			self::assertStringContainsString('"page"', (string) $row['object_types_json']);

			// Verify partition-aware PostgreSQL index inspector rolls up `objects` cleanly.
			$inspector = new PostgresIndexInspector($connection);
			$snapshot = $inspector->inspect();
			self::assertArrayHasKey('objects', $snapshot['tables']);
			self::assertTrue($snapshot['tables']['objects']['is_partitioned']);
			self::assertArrayNotHasKey('object_lookup', $snapshot['tables']);
			$objectIndexes = array_values(array_filter(
				$snapshot['indexes'],
				static fn (array $idx): bool => 'objects' === $idx['table_name'],
			));
			self::assertNotEmpty($objectIndexes);
		} finally {
			if ($connection->isTransactionActive()) {
				$connection->rollBack();
			}
		}
	}
}
