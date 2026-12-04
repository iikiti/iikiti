<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;

/**
 * Creates the `editor_locks` operational table for single-user exclusive block
 * editor locking with atomic PostgreSQL upserts and monotonic fencing tokens.
 */
final class Version20261204000000 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Create editor_locks table for exclusive block editor locking with fencing tokens.';
	}

	public function up(Schema $schema): void
	{
		if (!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
			throw new \RuntimeException('Editor locks migration requires PostgreSQL.');
		}

		$schemaName = (new ObjectLookupViewBuilder())->resolveSchemaName($this->connection);
		$table = $this->qualifiedTable($schemaName, 'editor_locks');

		$this->addSql(sprintf(
			'CREATE TABLE IF NOT EXISTS %s ('.
			'lock_key VARCHAR(128) PRIMARY KEY, '.
			'context_type VARCHAR(32) NOT NULL, '.
			'context_id BIGINT NOT NULL, '.
			'site_id BIGINT NOT NULL DEFAULT 0, '.
			'content_locale VARCHAR(32) DEFAULT NULL, '.
			'holder_user_id BIGINT NOT NULL, '.
			'holder_display_name VARCHAR(255) NOT NULL, '.
			'holder_tab_id VARCHAR(64) NOT NULL, '.
			'fencing_token BIGINT NOT NULL DEFAULT 1, '.
			'acquired_at TIMESTAMPTZ NOT NULL, '.
			'expires_at TIMESTAMPTZ NOT NULL'.
			')',
			$table,
		));

		$this->addSql(sprintf(
			'CREATE INDEX IF NOT EXISTS idx_editor_locks_expires_at ON %s (expires_at)',
			$table,
		));
	}

	public function down(Schema $schema): void
	{
		if (!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
			return;
		}

		$schemaName = (new ObjectLookupViewBuilder())->resolveSchemaName($this->connection);
		$table = $this->qualifiedTable($schemaName, 'editor_locks');

		$this->addSql(sprintf('DROP TABLE IF EXISTS %s', $table));
	}

	private function qualifiedTable(string $schemaName, string $tableName): string
	{
		$quotedSchema = $this->connection->quoteSingleIdentifier($schemaName);
		$quotedTable = $this->connection->quoteSingleIdentifier($tableName);

		return $quotedSchema.'.'.$quotedTable;
	}
}
