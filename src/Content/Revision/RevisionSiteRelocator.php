<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Revision;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use iikiti\CMS\Content\Revision\Target\RevisionTargetRegistry;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Doctrine\SitePartitionManager;
use iikiti\CMS\Entity\DbObject;

/**
 * Moves a target's revisions into the partitions of its new site.
 *
 * Revisions are immutable, so they are never copied: PostgreSQL row movement
 * relocates them when `site_id` changes, and the UPDATE trigger only allows
 * that when the new site equals the target's canonical `object_identity.site_id`.
 *
 * A planned move (future API/CLI) should call {@see prepare()} first, outside
 * any transaction, so the destination partition DDL autocommits. An ad-hoc
 * `setSiteId()` + flush relocates inside the flush transaction instead
 * (same exposure as the existing partition creation for objects).
 */
final readonly class RevisionSiteRelocator
{
	public function __construct(
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
		private SitePartitionManager $partitions,
		private RevisionTargetRegistry $targets,
	) {
	}

	/** Creates the destination partitions for every quarter the target's revisions span. */
	public function prepare(DbObject $target, int|string $newSiteId): void
	{
		$this->ensureDestinationPartitions((int) $target->getId(), $target->getSiteId(), $newSiteId);
	}

	/**
	 * Call after the target's identity row already carries the new site.
	 *
	 * @return int number of relocated revisions
	 */
	public function relocate(int $targetId, int|string $oldSiteId, int|string $newSiteId): int
	{
		$types = $this->targets->knownTypes();
		if ([] === $types) {
			return 0;
		}
		$this->ensureDestinationPartitions($targetId, $oldSiteId, $newSiteId);

		$this->connection->executeStatement(
			sprintf('UPDATE %s SET site_id = :new WHERE object_id = :id', $this->tableNames->resolve('content_publishing_states')),
			['new' => $newSiteId, 'id' => $targetId],
		);
		$this->connection->executeStatement(
			sprintf('UPDATE %s SET revoked_at = CURRENT_TIMESTAMP WHERE object_id = :id AND revoked_at IS NULL', $this->tableNames->resolve('content_preview_links')),
			['id' => $targetId],
		);

		return (int) $this->connection->executeStatement(
			sprintf(
				'UPDATE %s SET site_id = :new WHERE site_id = :old AND target_type IN (:types) AND target_id = :id',
				$this->tableNames->resolve('content_revisions'),
			),
			['new' => $newSiteId, 'old' => $oldSiteId, 'types' => $types, 'id' => $targetId],
			['types' => ArrayParameterType::STRING],
		);
	}

	private function ensureDestinationPartitions(int $targetId, int|string $oldSiteId, int|string $newSiteId): void
	{
		$types = $this->targets->knownTypes();
		if ([] === $types) {
			return;
		}

		$quarters = $this->connection->fetchFirstColumn(
			sprintf(
				"SELECT DISTINCT to_char(date_trunc('quarter', created_date), 'YYYY-MM-DD') FROM %s WHERE site_id = :old AND target_type IN (:types) AND target_id = :id",
				$this->tableNames->resolve('content_revisions'),
			),
			['old' => $oldSiteId, 'types' => $types, 'id' => $targetId],
			['types' => ArrayParameterType::STRING],
		);
		foreach ($quarters as $quarterStart) {
			$this->partitions->ensurePartition('content_revisions', $newSiteId, new \DateTimeImmutable((string) $quarterStart, new \DateTimeZone('UTC')));
		}
	}
}
