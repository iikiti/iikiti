<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Support;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Doctrine\SitePartitionManager;

/**
 * Cleans up site-scoped PostgreSQL partitions created by integration tests so
 * repeated test runs do not accumulate hundreds of partitions in pg_tables.
 */
final class TestPartitionManager
{
	/**
	 * @param list<int> $siteIds
	 */
	public static function dropSitePartitions(
		Connection $connection,
		DatabaseTableNameResolver $tables,
		array $siteIds,
		?SitePartitionManager $manager = null,
	): void {
		$rawSchema = $tables->getSchema();
		$schema = '' !== $rawSchema ? $rawSchema : null;
		foreach (array_unique($siteIds) as $siteId) {
			if ($siteId <= 1) {
				continue;
			}
			foreach (SitePartitionManager::ROOT_TABLES as $rootTable) {
				$table = sprintf('%s_site_%d', $rootTable, $siteId);
				$qualified = null !== $schema
					? sprintf('%s.%s', $connection->quoteSingleIdentifier($schema), $connection->quoteSingleIdentifier($table))
					: $connection->quoteSingleIdentifier($table);
				$connection->executeStatement(sprintf('DROP TABLE IF EXISTS %s CASCADE', $qualified));
				$manager?->forget($rootTable, $siteId);
			}
		}
	}

	/**
	 * Drops orphaned test partitions (site_id > 1 whose site row no longer exists)
	 * and removes stale `*.example.test` sites/objects left behind by interrupted runs.
	 */
	public static function pruneOrphanedTestPartitions(Connection $connection, DatabaseTableNameResolver $tables): int
	{
		$rawSchema = $tables->getSchema();
		$schema = '' !== $rawSchema ? $rawSchema : 'public';

		// Remove stale *.test sites (including partial orphans missing domain properties) and their owned objects first.
		$staleSiteIds = array_map(
			static fn (mixed $v): int => (int) $v,
			$connection->fetchFirstColumn(sprintf(
				"SELECT o.id FROM %s o LEFT JOIN %s p ON p.object_id = o.id AND p.name = 'domain' WHERE o.type = 'site' AND o.id > 10 AND (p.value IS NULL OR p.value::text LIKE '%%.test%%')",
				$tables->resolve('object_lookup'),
				$tables->resolve('object_properties'),
			)),
		);
		if ([] !== $staleSiteIds) {
			$idList = implode(',', $staleSiteIds);
			$connection->executeStatement(sprintf('DELETE FROM %s WHERE site_id IN (%s)', $tables->resolve('content_publishing_states'), $idList));
			$connection->executeStatement(sprintf('DELETE FROM %s WHERE site_id IN (%s)', $tables->resolve('workflow_instances'), $idList));
			$connection->executeStatement(sprintf('DELETE FROM %s WHERE site_id IN (%s)', $tables->resolve('content_preview_links'), $idList));
			$connection->executeStatement(sprintf('DELETE FROM %s WHERE object_id IN (%s)', $tables->resolve('object_properties'), $idList));
			$connection->executeStatement(sprintf('DELETE FROM %s WHERE id IN (%s)', $tables->resolve('object_lookup'), $idList));
		}

		$liveSiteIds = array_flip(array_map(
			static fn (mixed $v): int => (int) $v,
			$connection->fetchFirstColumn(sprintf("SELECT id FROM %s WHERE type = 'site'", $tables->resolve('object_lookup'))),
		));

		$rows = $connection->fetchFirstColumn(
			"SELECT tablename FROM pg_tables WHERE schemaname = :schema AND (tablename ~ '^objects_site_[0-9]+$' OR tablename ~ '^content_revisions_site_[0-9]+$')",
			['schema' => $schema],
		);

		$dropped = 0;
		foreach ($rows as $tableName) {
			if (!is_string($tableName) || 1 !== preg_match('/_site_(\d+)$/', $tableName, $m)) {
				continue;
			}
			$siteId = (int) $m[1];
			if ($siteId <= 1 || isset($liveSiteIds[$siteId])) {
				continue;
			}
			$qualified = sprintf('%s.%s', $connection->quoteSingleIdentifier($schema), $connection->quoteSingleIdentifier($tableName));
			$connection->executeStatement(sprintf('DROP TABLE IF EXISTS %s CASCADE', $qualified));
			++$dropped;
		}

		return $dropped;
	}
}
