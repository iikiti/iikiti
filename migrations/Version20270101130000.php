<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;

/**
 * Creates `cp_site_database_configs` for storing encrypted per-site database
 * settings on the Distributed Control Plane.
 */
final class Version20270101130000 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Create cp_site_database_configs table for per-site database provisioning.';
	}

	public function up(Schema $schema): void
	{
		$viewBuilder = new ObjectLookupViewBuilder();
		$schemaName = $viewBuilder->resolveSchemaName($this->connection);
		$q = fn (string $name): string => $this->connection->quoteSingleIdentifier($schemaName).'.'.$this->connection->quoteSingleIdentifier($name);

		$this->addSql(sprintf(
			<<<'SQL'
				CREATE TABLE IF NOT EXISTS %s (
					id BIGSERIAL PRIMARY KEY,
					site_id BIGINT NOT NULL UNIQUE REFERENCES %s(id) ON DELETE CASCADE,
					driver VARCHAR(32) NOT NULL DEFAULT 'pgsql',
					host VARCHAR(255) NOT NULL,
					port INT NOT NULL DEFAULT 5432,
					database_name VARCHAR(128) NOT NULL,
					username VARCHAR(128) NOT NULL,
					password_encrypted TEXT DEFAULT NULL,
					password_key_id VARCHAR(64) DEFAULT NULL,
					schema_name VARCHAR(64) NOT NULL DEFAULT 'public',
					ssl_mode VARCHAR(32) NOT NULL DEFAULT 'prefer',
					table_prefix VARCHAR(64) NOT NULL,
					connection_status VARCHAR(32) NOT NULL DEFAULT 'unverified',
					last_verified_at TIMESTAMPTZ DEFAULT NULL,
					last_error TEXT DEFAULT NULL,
					created_at TIMESTAMPTZ NOT NULL,
					updated_at TIMESTAMPTZ NOT NULL
				)
				SQL,
			$q('cp_site_database_configs'),
			$q('object_identity'),
		));
	}

	public function down(Schema $schema): void
	{
		$viewBuilder = new ObjectLookupViewBuilder();
		$schemaName = $viewBuilder->resolveSchemaName($this->connection);
		$q = fn (string $name): string => $this->connection->quoteSingleIdentifier($schemaName).'.'.$this->connection->quoteSingleIdentifier($name);

		$this->addSql(sprintf('DROP TABLE IF EXISTS %s', $q('cp_site_database_configs')));
	}
}
