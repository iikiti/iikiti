<?php

declare(strict_types=1);

namespace iikiti\CMS\Doctrine;

use Doctrine\DBAL\Connection;

/** Creates the site and calendar-quarter partitions needed by object writes. */
final readonly class ObjectPartitionManager
{
	private SitePartitionManager $partitions;

	public function __construct(Connection $connection, DatabaseTableNameResolver $tableNames)
	{
		$this->partitions = new SitePartitionManager($connection, $tableNames);
	}

	public function ensurePartition(int|string $siteId, \DateTimeInterface $createdDate): void
	{
		$this->partitions->ensurePartition('objects', $siteId, $createdDate);
	}

	public static function normalizeSiteId(int|float|string $siteId): string
	{
		return SitePartitionManager::normalizeSiteId($siteId);
	}
}
