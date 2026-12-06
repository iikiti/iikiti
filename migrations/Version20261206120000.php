<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;

final class Version20261206120000 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Add composite index on audit_log_entries (parent_id, action) for sub-event filtering';
	}

	public function up(Schema $schema): void
	{
		$schemaName = (new ObjectLookupViewBuilder())->resolveSchemaName($this->connection);
		$table = $this->qualifiedName($schemaName, 'audit_log_entries');

		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_audit_parent_action ON %s (parent_id, action)', $table));
	}

	public function down(Schema $schema): void
	{
		$schemaName = (new ObjectLookupViewBuilder())->resolveSchemaName($this->connection);
		$index = $this->qualifiedName($schemaName, 'idx_audit_parent_action');

		$this->addSql(sprintf('DROP INDEX IF EXISTS %s', $index));
	}

	private function qualifiedName(string $schemaName, string $identifier): string
	{
		return sprintf(
			'%s.%s',
			$this->connection->quoteSingleIdentifier($schemaName),
			$this->connection->quoteSingleIdentifier($identifier),
		);
	}
}
