<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Revision;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;

/**
 * Detaches a user's identity from the revisions they authored. This is the only
 * UPDATE the immutability trigger allows (author_id/author_label -> NULL).
 *
 * There is no user-erasure feature yet; this is wired to user deletion through
 * {@see RevisionAuthorRedactionListener} and is callable by any future erasure flow.
 */
final readonly class RevisionAuthorRedactor
{
	public function __construct(
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
	) {
	}

	/** @return int number of redacted revisions */
	public function redact(int|string $userId): int
	{
		return (int) $this->connection->executeStatement(
			sprintf('UPDATE %s SET author_id = NULL, author_label = NULL WHERE author_id = :user', $this->tableNames->resolve('content_revisions')),
			['user' => $userId],
		);
	}
}
