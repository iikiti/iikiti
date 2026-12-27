<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;

/**
 * Creates the unique index on `object_identity(uuid)` concurrently outside a transaction.
 */
final class Version20261227120100 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Create unique index on object_identity(uuid) concurrently.';
	}

	public function isTransactional(): bool
	{
		return false;
	}

	public function up(Schema $schema): void
	{
		$viewBuilder = new ObjectLookupViewBuilder();
		$schemaName = $viewBuilder->resolveSchemaName($this->connection);
		$identity = $this->connection->quoteSingleIdentifier($schemaName).'.'.$this->connection->quoteSingleIdentifier('object_identity');

		$this->addSql(sprintf('CREATE UNIQUE INDEX CONCURRENTLY IF NOT EXISTS uniq_object_identity_uuid ON %s (uuid)', $identity));
	}

	public function down(Schema $schema): void
	{
		$viewBuilder = new ObjectLookupViewBuilder();
		$schemaName = $viewBuilder->resolveSchemaName($this->connection);
		$index = $this->connection->quoteSingleIdentifier($schemaName).'.'.$this->connection->quoteSingleIdentifier('uniq_object_identity_uuid');

		$this->addSql(sprintf('DROP INDEX CONCURRENTLY IF EXISTS %s', $index));
	}
}
