<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;

final class Version20261206130000 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Add composite indexes on object_properties (object_id, name) and (name, object_id)';
	}

	public function up(Schema $schema): void
	{
		$schemaName = new ObjectLookupViewBuilder()->resolveSchemaName($this->connection);
		$table = $this->qualifiedName($schemaName, 'object_properties');

		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_object_properties_object_name ON %s (object_id, name)', $table));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_object_properties_name_object ON %s (name, object_id)', $table));
	}

	public function down(Schema $schema): void
	{
		$schemaName = new ObjectLookupViewBuilder()->resolveSchemaName($this->connection);

		$this->addSql(sprintf('DROP INDEX IF EXISTS %s', $this->qualifiedName($schemaName, 'idx_object_properties_object_name')));
		$this->addSql(sprintf('DROP INDEX IF EXISTS %s', $this->qualifiedName($schemaName, 'idx_object_properties_name_object')));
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
