<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Revision;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;

/**
 * Hands out per-target revision numbers. `(target, number)` cannot be a unique
 * constraint on the partitioned revisions table (it omits the partition key
 * `created_date`), so this single-row-per-target upsert is the DB-enforced
 * allocator: concurrent writers serialize on the row and never get a duplicate.
 */
final readonly class RevisionNumberAllocator
{
	public function __construct(
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
	) {
	}

	public function next(string $targetType, int $targetId): int
	{
		return (int) $this->connection->fetchOne(
			sprintf(
				'INSERT INTO %1$s (target_type, target_id, last_revision_number) VALUES (:type, :id, 1) '.
				'ON CONFLICT (target_type, target_id) DO UPDATE SET last_revision_number = %1$s.last_revision_number + 1 '.
				'RETURNING last_revision_number',
				$this->tableNames->resolve('content_revision_heads'),
			),
			['type' => $targetType, 'id' => $targetId],
		);
	}
}
