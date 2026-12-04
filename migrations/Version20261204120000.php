<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;

final class Version20261204120000 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Create site_transfer_table_row_map for mapping registered non-DbObject table rows during Site Transfer.';
	}

	public function up(Schema $schema): void
	{
		if (!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
			throw new \RuntimeException('Site transfer table row map migration requires PostgreSQL.');
		}

		$schemaName = (new ObjectLookupViewBuilder())->resolveSchemaName($this->connection);
		$table = $this->qualifiedTable($schemaName, 'site_transfer_table_row_map');
		$identity = $this->qualifiedTable($schemaName, 'object_identity');

		$this->addSql(sprintf(
			'CREATE TABLE IF NOT EXISTS %s ('.
			'source_instance_id UUID NOT NULL, '.
			'source_site_id BIGINT NOT NULL, '.
			'table_name VARCHAR(63) NOT NULL, '.
			'source_row_key VARCHAR(255) NOT NULL, '.
			'destination_site_id BIGINT NOT NULL, '.
			'destination_row_key VARCHAR(255) NOT NULL, '.
			'created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, '.
			'updated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, '.
			'PRIMARY KEY (source_instance_id, source_site_id, table_name, source_row_key, destination_site_id), '.
			'CONSTRAINT fk_site_transfer_table_row_site FOREIGN KEY (destination_site_id) REFERENCES %s (id) ON DELETE CASCADE'.
			')',
			$table,
			$identity,
		));

		$this->addSql(sprintf(
			'CREATE INDEX IF NOT EXISTS idx_site_transfer_table_row_dest ON %s (destination_site_id, table_name, destination_row_key)',
			$table,
		));
	}

	public function down(Schema $schema): void
	{
		$schemaName = (new ObjectLookupViewBuilder())->resolveSchemaName($this->connection);
		$table = $this->qualifiedTable($schemaName, 'site_transfer_table_row_map');
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s', $table));
	}

	private function qualifiedTable(string $schemaName, string $tableName): string
	{
		return '' !== $schemaName ? $schemaName.'.'.$tableName : $tableName;
	}
}
