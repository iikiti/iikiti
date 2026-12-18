<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;

/**
 * Adds nullable parent_place_key and source_key columns to workflow_tasks to
 * support idempotent supplemental tasks (e.g., review @mention tasks).
 */
final class Version20261218100000 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Add parent_place_key and source_key columns and indexes to workflow_tasks for supplemental tasks.';
	}

	public function up(Schema $schema): void
	{
		if (!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
			throw new \RuntimeException('Workflow task supplemental columns migration requires PostgreSQL.');
		}

		$schemaName = new ObjectLookupViewBuilder()->resolveSchemaName($this->connection);
		$table = $this->qualified($schemaName, 'workflow_tasks');

		$this->addSql(sprintf(
			'ALTER TABLE %s ADD COLUMN IF NOT EXISTS parent_place_key VARCHAR(128) DEFAULT NULL, ADD COLUMN IF NOT EXISTS source_key VARCHAR(128) DEFAULT NULL',
			$table,
		));
		$this->addSql(sprintf(
			'CREATE INDEX IF NOT EXISTS idx_workflow_task_parent_place ON %s (instance_id, parent_place_key, status)',
			$table,
		));
		$this->addSql(sprintf(
			"CREATE UNIQUE INDEX IF NOT EXISTS uq_workflow_task_active_source ON %s (instance_id, source_key) WHERE source_key IS NOT NULL AND status IN ('open', 'claimed')",
			$table,
		));
	}

	public function down(Schema $schema): void
	{
		$schemaName = new ObjectLookupViewBuilder()->resolveSchemaName($this->connection);
		$table = $this->qualified($schemaName, 'workflow_tasks');

		$this->addSql(sprintf('DROP INDEX IF EXISTS %s', $this->qualified($schemaName, 'uq_workflow_task_active_source')));
		$this->addSql(sprintf('DROP INDEX IF EXISTS %s', $this->qualified($schemaName, 'idx_workflow_task_parent_place')));
		$this->addSql(sprintf('ALTER TABLE %s DROP COLUMN IF EXISTS source_key, DROP COLUMN IF EXISTS parent_place_key', $table));
	}

	private function qualified(string $schemaName, string $identifier): string
	{
		$platform = $this->connection->getDatabasePlatform();

		return $platform->quoteSingleIdentifier($schemaName).'.'.$platform->quoteSingleIdentifier($identifier);
	}
}
