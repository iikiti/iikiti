<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;

/**
 * Adds nullable `activated_at` column to `impersonation_sessions` so activation
 * tokens can be atomically consumed exactly once.
 */
final class Version20261223000000 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Add activated_at column to impersonation_sessions for one-time activation token consumption';
	}

	public function up(Schema $schema): void
	{
		if (!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
			throw new \RuntimeException('Impersonation activation migration requires PostgreSQL.');
		}

		$schemaName = new ObjectLookupViewBuilder()->resolveSchemaName($this->connection);
		$q = '"'.str_replace('"', '""', $schemaName).'"';

		$this->addSql(sprintf(
			'ALTER TABLE %1$s.impersonation_sessions ADD COLUMN IF NOT EXISTS activated_at TIMESTAMPTZ DEFAULT NULL',
			$q,
		));
	}

	public function down(Schema $schema): void
	{
		if (!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
			throw new \RuntimeException('Impersonation activation migration requires PostgreSQL.');
		}

		$schemaName = new ObjectLookupViewBuilder()->resolveSchemaName($this->connection);
		$q = '"'.str_replace('"', '""', $schemaName).'"';

		$this->addSql(sprintf(
			'ALTER TABLE %1$s.impersonation_sessions DROP COLUMN IF EXISTS activated_at',
			$q,
		));
	}
}
