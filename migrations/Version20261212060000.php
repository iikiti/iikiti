<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;

/**
 * Adds standalone tables `content_type_schema_migrations` and
 * `content_type_schema_migration_values` for safe ContentTypeDefinition schema
 * evolution (durable write lock, staged value transforms, and backups).
 */
final class Version20261212060000 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Create content_type_schema_migrations and content_type_schema_migration_values tables.';
	}

	public function up(Schema $schema): void
	{
		if (!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
			throw new \RuntimeException('Schema evolution migration requires PostgreSQL.');
		}

		$schemaName = new ObjectLookupViewBuilder()->resolveSchemaName($this->connection);
		$migrations = $this->qualified($schemaName, 'content_type_schema_migrations');
		$values = $this->qualified($schemaName, 'content_type_schema_migration_values');
		$objectIdentity = $this->qualified($schemaName, 'object_identity');

		$this->addSql(sprintf(<<<'SQL'
				CREATE TABLE IF NOT EXISTS %s (
					id BIGSERIAL PRIMARY KEY,
					content_type_id BIGINT NOT NULL REFERENCES %s(id) ON DELETE CASCADE,
					site_id BIGINT NOT NULL DEFAULT 0,
					content_type_slug VARCHAR(64) NOT NULL,
					from_version INTEGER NOT NULL,
					to_version INTEGER NOT NULL,
					old_schema JSONB NOT NULL DEFAULT '[]'::jsonb,
					new_schema JSONB NOT NULL DEFAULT '[]'::jsonb,
					operations JSONB NOT NULL DEFAULT '[]'::jsonb,
					status VARCHAR(32) NOT NULL DEFAULT 'running',
					actor_id BIGINT NOT NULL DEFAULT 0,
					actor_type VARCHAR(16) NOT NULL DEFAULT 'user',
					batch_job_id BIGINT DEFAULT NULL,
					affected_entries INTEGER NOT NULL DEFAULT 0,
					affected_values INTEGER NOT NULL DEFAULT 0,
					failed_values INTEGER NOT NULL DEFAULT 0,
					error_message TEXT DEFAULT NULL,
					followup_state JSONB NOT NULL DEFAULT '{}'::jsonb,
					pruned_at TIMESTAMPTZ DEFAULT NULL,
					created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
					completed_at TIMESTAMPTZ DEFAULT NULL
				)
			SQL, $migrations, $objectIdentity));

		$this->addSql(sprintf(<<<'SQL'
				CREATE UNIQUE INDEX IF NOT EXISTS uniq_ct_schema_migrations_active_lock
				ON %s (content_type_id)
				WHERE status IN ('running', 'finalizing')
			SQL, $migrations));

		$this->addSql(sprintf(<<<'SQL'
				CREATE INDEX IF NOT EXISTS idx_ct_schema_migrations_ct_created
				ON %s (content_type_id, created_at DESC)
			SQL, $migrations));

		$this->addSql(sprintf(<<<'SQL'
				CREATE INDEX IF NOT EXISTS idx_ct_schema_migrations_slug_active
				ON %s (content_type_slug)
				WHERE status IN ('running', 'finalizing')
			SQL, $migrations));

		$this->addSql(sprintf(<<<'SQL'
				CREATE TABLE IF NOT EXISTS %s (
					id BIGSERIAL PRIMARY KEY,
					run_id BIGINT NOT NULL REFERENCES %s(id) ON DELETE CASCADE,
					object_id BIGINT NOT NULL REFERENCES %s(id) ON DELETE CASCADE,
					site_id BIGINT NOT NULL DEFAULT 0,
					property_name VARCHAR(255) NOT NULL,
					new_property_name VARCHAR(255) DEFAULT NULL,
					old_value JSONB DEFAULT NULL,
					new_value JSONB DEFAULT NULL,
					existed_before BOOLEAN NOT NULL DEFAULT TRUE,
					action VARCHAR(16) NOT NULL,
					created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
				)
			SQL, $values, $migrations, $objectIdentity));

		$this->addSql(sprintf(<<<'SQL'
				CREATE INDEX IF NOT EXISTS idx_ct_schema_migration_values_run_object
				ON %s (run_id, object_id)
			SQL, $values));

		$this->addSql(sprintf(<<<'SQL'
				CREATE INDEX IF NOT EXISTS idx_ct_schema_migration_values_created
				ON %s (created_at)
			SQL, $values));
	}

	public function down(Schema $schema): void
	{
		$schemaName = new ObjectLookupViewBuilder()->resolveSchemaName($this->connection);
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s', $this->qualified($schemaName, 'content_type_schema_migration_values')));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s', $this->qualified($schemaName, 'content_type_schema_migrations')));
	}

	private function qualified(string $schemaName, string $table): string
	{
		return '' !== $schemaName ? sprintf('"%s"."%s"', $schemaName, $table) : sprintf('"%s"', $table);
	}
}
