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
		/** @var \ArrayObject<int, string> $statements */
		$statements = new \ArrayObject();
		/** @var \ArrayObject<int, string> $lockKeys */
		$lockKeys = new \ArrayObject();
		$connection = $this->connection($statements, $lockKeys, false);

		$manager = new SitePartitionManager($connection, new DatabaseTableNameResolver($connection));
		$manager->ensurePartition('content_revisions', '007', new \DateTimeImmutable('2026-11-11T00:00:00Z'));

		$recorded = $statements->getArrayCopy();
		self::assertStringContainsString('"content_revisions_site_7" PARTITION OF "content_revisions" FOR VALUES IN (7) PARTITION BY RANGE ("created_date")', $recorded[0]);
		self::assertStringContainsString('"content_revisions_site_7_2026_q4" PARTITION OF "content_revisions_site_7" FOR VALUES FROM (\'2026-10-01\') TO (\'2027-01-01\')', $recorded[1]);
		self::assertSame(['iikiti.content_revisions.partition.site.7', 'iikiti.content_revisions.partition.site.7'], $lockKeys->getArrayCopy());
	}

	public function testRejectsRootTablesOutsideTheAllowList(): void
	{
		/** @var \ArrayObject<int, string> $statements */
		$statements = new \ArrayObject();
		/** @var \ArrayObject<int, string> $lockKeys */
		$lockKeys = new \ArrayObject();
		$connection = $this->connection($statements, $lockKeys, false);
		$manager = new SitePartitionManager($connection, new DatabaseTableNameResolver($connection));

		$this->expectException(\InvalidArgumentException::class);
		try {
			$manager->ensurePartition('users; DROP TABLE x', 1, new \DateTimeImmutable());
		} finally {
			self::assertSame([], $statements->getArrayCopy());
		}
	}

	public function testMemoizesOnlyDdlThatAutocommittedAndCanForget(): void
	{
		/** @var \ArrayObject<int, string> $statements */
		$statements = new \ArrayObject();
		/** @var \ArrayObject<int, string> $lockKeys */
		$lockKeys = new \ArrayObject();
		$date = new \DateTimeImmutable('2026-02-01T00:00:00Z');

		$inTransaction = $this->connection($statements, $lockKeys, true);
		$manager = new SitePartitionManager($inTransaction, new DatabaseTableNameResolver($inTransaction));
		$manager->ensurePartition('objects', 3, $date);
		$manager->ensurePartition('objects', 3, $date);
		self::assertCount(4, $statements->getArrayCopy(), 'DDL inside an outer transaction is never memoized.');

		/** @var \ArrayObject<int, string> $statements */
		$statements = new \ArrayObject();
		/** @var \ArrayObject<int, string> $lockKeys */
		$lockKeys = new \ArrayObject();
		$autocommit = $this->connection($statements, $lockKeys, false);
		$manager = new SitePartitionManager($autocommit, new DatabaseTableNameResolver($autocommit));
		$manager->ensurePartition('objects', 3, $date);
		$manager->ensurePartition('objects', 3, $date);
		self::assertCount(2, $statements->getArrayCopy());

		$manager->forget('objects', 3);
		$manager->ensurePartition('objects', 3, $date);
		self::assertCount(4, $statements->getArrayCopy());

		$manager->reset();
		$manager->ensurePartition('objects', 3, $date);
		self::assertCount(6, $statements->getArrayCopy());
	}

	/**
	 * @param \ArrayObject<int, string> $statements
	 * @param \ArrayObject<int, string> $lockKeys
	 */
	private function connection(\ArrayObject $statements, \ArrayObject $lockKeys, bool $transactionActive): Connection
	{
		$connection = self::createStub(Connection::class);
		$connection->method('quoteSingleIdentifier')->willReturnCallback(static fn (string $name): string => '"'.$name.'"');
		$connection->method('quote')->willReturnCallback(static fn (string $value): string => "'".$value."'");
		$connection->method('isTransactionActive')->willReturn($transactionActive);
		$connection->method('fetchOne')->willReturnCallback(
			static function (string $sql, array $params = []) use ($lockKeys): bool {
				$lockKeys->append((string) ($params['lock_key'] ?? ''));

				return true;
			},
		);
		$connection->method('executeStatement')->willReturnCallback(
			static function (string $sql) use ($statements): int {
				$statements->append($sql);

				return 0;
			},
		);

		return $connection;
	}
}
