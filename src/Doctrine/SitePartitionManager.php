<?php

declare(strict_types=1);

namespace iikiti\CMS\Doctrine;

use Doctrine\DBAL\Connection;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Creates the site and calendar-quarter partitions of a site-partitioned root
 * table (`objects`, `content_revisions`).
 *
 * Partition DDL takes locks on the parent table. Call it while no transaction
 * is open (so the DDL autocommits and its locks are released immediately)
 * wherever the caller will afterwards hold row locks.
 */
final class SitePartitionManager implements ResetInterface
{
	/** Allow-list: root table names are interpolated into DDL. */
	public const ROOT_TABLES = ['objects', 'content_revisions'];

	/** @var array<string,true> */
	private array $ensured = [];

	public function __construct(
		private readonly Connection $connection,
		private readonly DatabaseTableNameResolver $tableNames,
	) {
	}

	public function ensurePartition(string $rootTable, int|string $siteId, \DateTimeInterface $createdDate): void
	{
		if (!in_array($rootTable, self::ROOT_TABLES, true)) {
			throw new \InvalidArgumentException(sprintf('"%s" is not a site-partitioned table.', $rootTable));
		}

		$siteId = self::normalizeSiteId($siteId);
		$year = (int) $createdDate->format('Y');
		$month = (int) $createdDate->format('n');
		$quarter = intdiv($month - 1, 3) + 1;
		$memoKey = sprintf('%s|%s|%04d|%d', $rootTable, $siteId, $year, $quarter);
		if (isset($this->ensured[$memoKey])) {
			return;
		}

		$startMonth = (($quarter - 1) * 3) + 1;
		$start = new \DateTimeImmutable(sprintf('%04d-%02d-01', $year, $startMonth));
		$end = $start->modify('+3 months');
		$sitePartition = sprintf('%s_site_%s', $rootTable, $siteId);
		$datePartition = sprintf('%s_site_%s_%04d_q%d', $rootTable, $siteId, $year, $quarter);
		$lockKey = sprintf('iikiti.%s.partition.site.%s', $rootTable, $siteId);
		$wasInTransaction = $this->connection->isTransactionActive();

		// Inside a transaction use a transaction-scoped lock: it is released on commit AND rollback, whereas a
		// session lock could never be released once a failed DDL statement aborted the surrounding transaction.
		if ($wasInTransaction) {
			$this->connection->fetchOne('SELECT pg_advisory_xact_lock(hashtext(:lock_key))', ['lock_key' => $lockKey]);
			$this->createPartitions($rootTable, $siteId, $sitePartition, $datePartition, $start, $end);

			return;
		}

		$this->connection->fetchOne('SELECT pg_advisory_lock(hashtext(:lock_key))', ['lock_key' => $lockKey]);
		try {
			$this->createPartitions($rootTable, $siteId, $sitePartition, $datePartition, $start, $end);
		} finally {
			$this->connection->fetchOne('SELECT pg_advisory_unlock(hashtext(:lock_key))', ['lock_key' => $lockKey]);
		}

		// Only trust DDL that autocommitted: DDL inside an outer transaction may still roll back.
		$this->ensured[$memoKey] = true;
	}

	/**
	 * Creates a quarterly RANGE(created_date) partition directly under a
	 * site-prefixed root table (`site_{id}_objects` or `site_{id}_content_revisions`)
	 * with no outer LIST(site_id) partition.
	 */
	public function ensureSiteTableQuarterPartition(string $rootTable, int $siteId, \DateTimeInterface $createdDate): void
	{
		if (!in_array($rootTable, self::ROOT_TABLES, true)) {
			throw new \InvalidArgumentException(sprintf('"%s" is not a site-partitioned table.', $rootTable));
		}
		if ($siteId <= 0) {
			throw new \InvalidArgumentException('Site ID must be a positive integer.');
		}

		$year = (int) $createdDate->format('Y');
		$month = (int) $createdDate->format('n');
		$quarter = intdiv($month - 1, 3) + 1;
		$memoKey = sprintf('site_prefixed|%s|%d|%04d|%d', $rootTable, $siteId, $year, $quarter);
		if (isset($this->ensured[$memoKey])) {
			return;
		}

		$startMonth = (($quarter - 1) * 3) + 1;
		$start = new \DateTimeImmutable(sprintf('%04d-%02d-01', $year, $startMonth));
		$end = $start->modify('+3 months');
		$parentTable = SiteTableRegistry::formatSiteTableName($rootTable, $siteId);
		$datePartition = sprintf('%s_%04d_q%d', $parentTable, $year, $quarter);
		$lockKey = sprintf('iikiti.%s.partition.site_prefixed.%d', $rootTable, $siteId);
		$wasInTransaction = $this->connection->isTransactionActive();

		if ($wasInTransaction) {
			$this->connection->fetchOne('SELECT pg_advisory_xact_lock(hashtext(:lock_key))', ['lock_key' => $lockKey]);
			$this->createQuarterPartition($parentTable, $datePartition, $start, $end);

			return;
		}

		$this->connection->fetchOne('SELECT pg_advisory_lock(hashtext(:lock_key))', ['lock_key' => $lockKey]);
		try {
			$this->createQuarterPartition($parentTable, $datePartition, $start, $end);
		} finally {
			$this->connection->fetchOne('SELECT pg_advisory_unlock(hashtext(:lock_key))', ['lock_key' => $lockKey]);
		}

		$this->ensured[$memoKey] = true;
	}

	/**
	 * Drops site-prefixed views/tables belonging to `$siteId` and clears
	 * memoized partition state for that site.
	 *
	 * @param list<string> $baseTableNames
	 */
	public function dropSiteTables(int $siteId, array $baseTableNames): void
	{
		if ($siteId <= 0) {
			throw new \InvalidArgumentException('Site ID must be a positive integer.');
		}

		foreach ($baseTableNames as $baseTable) {
			SiteTableRegistry::assertValidBaseTable($baseTable);
		}

		if (in_array('object_lookup', $baseTableNames, true)) {
			$viewName = $this->tableNames->resolveSiteTable('object_lookup', $siteId);
			$this->connection->executeStatement(sprintf('DROP VIEW IF EXISTS %s CASCADE', $viewName));
		}

		foreach ($baseTableNames as $baseTable) {
			if ('object_lookup' === $baseTable) {
				continue;
			}
			$resolved = $this->tableNames->resolveSiteTable($baseTable, $siteId);
			$this->connection->executeStatement(sprintf('DROP TABLE IF EXISTS %s CASCADE', $resolved));
		}

		$prefixedNeedle = sprintf('|%d|', $siteId);
		foreach (array_keys($this->ensured) as $key) {
			if (str_contains($key, $prefixedNeedle)) {
				unset($this->ensured[$key]);
			}
		}
	}

	/** Drops memoized entries for a site, e.g. after "no partition of relation found for row". */
	public function forget(string $rootTable, int|string $siteId): void
	{
		$prefix = sprintf('%s|%s|', $rootTable, self::normalizeSiteId($siteId));
		foreach (array_keys($this->ensured) as $key) {
			if (str_starts_with($key, $prefix)) {
				unset($this->ensured[$key]);
			}
		}
	}

	#[\Override]
	public function reset(): void
	{
		$this->ensured = [];
	}

	private function createQuarterPartition(string $parentTable, string $datePartition, \DateTimeImmutable $start, \DateTimeImmutable $end): void
	{
		$this->connection->executeStatement(sprintf(
			'CREATE TABLE IF NOT EXISTS %s PARTITION OF %s FOR VALUES FROM (%s) TO (%s)',
			$this->tableNames->resolve($datePartition),
			$this->tableNames->resolve($parentTable),
			$this->connection->quote($start->format('Y-m-d')),
			$this->connection->quote($end->format('Y-m-d')),
		));
	}

	private function createPartitions(string $rootTable, string $siteId, string $sitePartition, string $datePartition, \DateTimeImmutable $start, \DateTimeImmutable $end): void
	{
		$this->connection->executeStatement(sprintf(
			'CREATE TABLE IF NOT EXISTS %s PARTITION OF %s FOR VALUES IN (%s) PARTITION BY RANGE (%s)',
			$this->tableNames->resolve($sitePartition),
			$this->tableNames->resolve($rootTable),
			$siteId,
			$this->connection->quoteSingleIdentifier('created_date'),
		));
		$this->connection->executeStatement(sprintf(
			'CREATE TABLE IF NOT EXISTS %s PARTITION OF %s FOR VALUES FROM (%s) TO (%s)',
			$this->tableNames->resolve($datePartition),
			$this->tableNames->resolve($sitePartition),
			$this->connection->quote($start->format('Y-m-d')),
			$this->connection->quote($end->format('Y-m-d')),
		));
	}

	public static function normalizeSiteId(int|float|string $siteId): string
	{
		if (is_float($siteId)) {
			if (!is_finite($siteId) || $siteId < 0 || floor($siteId) !== $siteId) {
				throw new \InvalidArgumentException('Object site IDs must be non-negative integers.');
			}
			$siteId = sprintf('%.0f', $siteId);
		}
		$siteId = (string) $siteId;
		if (1 !== preg_match('/^\d+$/', $siteId)) {
			throw new \InvalidArgumentException('Object site IDs must be non-negative decimal integers.');
		}

		$trimmed = ltrim($siteId, '0');

		return '' !== $trimmed ? $trimmed : '0';
	}
}
