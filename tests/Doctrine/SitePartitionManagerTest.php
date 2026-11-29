<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Doctrine;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Doctrine\SitePartitionManager;
use PHPUnit\Framework\TestCase;

final class SitePartitionManagerTest extends TestCase
{
	public function testContentRevisionPartitionsUseTheRootSpecificNamesAndLockKey(): void
	{
		$statements = [];
		$lockKeys = [];
		$connection = $this->connection($statements, $lockKeys, false);

		$manager = new SitePartitionManager($connection, new DatabaseTableNameResolver($connection));
		$manager->ensurePartition('content_revisions', '007', new \DateTimeImmutable('2026-11-11T00:00:00Z'));

		self::assertStringContainsString('"content_revisions_site_7" PARTITION OF "content_revisions" FOR VALUES IN (7) PARTITION BY RANGE ("created_date")', $statements[0]);
		self::assertStringContainsString('"content_revisions_site_7_2026_q4" PARTITION OF "content_revisions_site_7" FOR VALUES FROM (\'2026-10-01\') TO (\'2027-01-01\')', $statements[1]);
		self::assertSame(['iikiti.content_revisions.partition.site.7', 'iikiti.content_revisions.partition.site.7'], $lockKeys);
	}

	public function testRejectsRootTablesOutsideTheAllowList(): void
	{
		$statements = [];
		$lockKeys = [];
		$connection = $this->connection($statements, $lockKeys, false);
		$manager = new SitePartitionManager($connection, new DatabaseTableNameResolver($connection));

		$this->expectException(\InvalidArgumentException::class);
		try {
			$manager->ensurePartition('users; DROP TABLE x', 1, new \DateTimeImmutable());
		} finally {
			self::assertSame([], $statements);
		}
	}

	public function testMemoizesOnlyDdlThatAutocommittedAndCanForget(): void
	{
		$statements = [];
		$lockKeys = [];
		$date = new \DateTimeImmutable('2026-02-01T00:00:00Z');

		$inTransaction = $this->connection($statements, $lockKeys, true);
		$manager = new SitePartitionManager($inTransaction, new DatabaseTableNameResolver($inTransaction));
		$manager->ensurePartition('objects', 3, $date);
		$manager->ensurePartition('objects', 3, $date);
		self::assertCount(4, $statements, 'DDL inside an outer transaction is never memoized.');

		$statements = [];
		$lockKeys = [];
		$autocommit = $this->connection($statements, $lockKeys, false);
		$manager = new SitePartitionManager($autocommit, new DatabaseTableNameResolver($autocommit));
		$manager->ensurePartition('objects', 3, $date);
		$manager->ensurePartition('objects', 3, $date);
		self::assertCount(2, $statements);

		$manager->forget('objects', 3);
		$manager->ensurePartition('objects', 3, $date);
		self::assertCount(4, $statements);

		$manager->reset();
		$manager->ensurePartition('objects', 3, $date);
		self::assertCount(6, $statements);
	}

	/**
	 * @param list<string> $statements
	 * @param list<string> $lockKeys
	 */
	private function connection(array &$statements, array &$lockKeys, bool $transactionActive): Connection
	{
		$connection = $this->createStub(Connection::class);
		$connection->method('quoteSingleIdentifier')->willReturnCallback(static fn (string $name): string => '"'.$name.'"');
		$connection->method('quote')->willReturnCallback(static fn (string $value): string => "'".$value."'");
		$connection->method('isTransactionActive')->willReturn($transactionActive);
		$connection->method('fetchOne')->willReturnCallback(
			static function (string $sql, array $params = []) use (&$lockKeys): bool {
				$lockKeys[] = $params['lock_key'] ?? '';

				return true;
			},
		);
		$connection->method('executeStatement')->willReturnCallback(
			static function (string $sql) use (&$statements): int {
				$statements[] = $sql;

				return 0;
			},
		);

		return $connection;
	}
}
