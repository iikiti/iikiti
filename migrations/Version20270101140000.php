<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;

/**
 * Creates `api_connections` for custom scoped API & MCP credentials.
 */
final class Version20270101140000 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Create api_connections table for custom scoped API and MCP connections.';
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
					uuid VARCHAR(36) NOT NULL UNIQUE,
					name VARCHAR(120) NOT NULL,
					description TEXT DEFAULT NULL,
					owner_user_id BIGINT NOT NULL REFERENCES %s(id) ON DELETE CASCADE,
					created_by_user_id BIGINT NOT NULL,
					channel VARCHAR(16) NOT NULL DEFAULT 'both',
					token_prefix VARCHAR(24) NOT NULL,
					token_hash VARCHAR(64) NOT NULL UNIQUE,
					abilities JSONB NOT NULL DEFAULT '[]'::jsonb,
					denied_abilities JSONB NOT NULL DEFAULT '[]'::jsonb,
					granted_sudo_abilities JSONB NOT NULL DEFAULT '[]'::jsonb,
					site_scope VARCHAR(16) NOT NULL DEFAULT 'all',
					allowed_site_ids JSONB NOT NULL DEFAULT '[]'::jsonb,
					ip_allowlist JSONB NOT NULL DEFAULT '[]'::jsonb,
					rate_limit_per_minute INT DEFAULT NULL,
					expires_at TIMESTAMPTZ DEFAULT NULL,
					last_used_at TIMESTAMPTZ DEFAULT NULL,
					revoked_at TIMESTAMPTZ DEFAULT NULL,
					created_at TIMESTAMPTZ NOT NULL,
					updated_at TIMESTAMPTZ NOT NULL
				)
				SQL,
			$q('api_connections'),
			$q('object_identity'),
		));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_api_connections_owner ON %s (owner_user_id)', $q('api_connections')));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_api_connections_revoked ON %s (revoked_at)', $q('api_connections')));
	}

	public function down(Schema $schema): void
	{
		$viewBuilder = new ObjectLookupViewBuilder();
		$schemaName = $viewBuilder->resolveSchemaName($this->connection);
		$q = fn (string $name): string => $this->connection->quoteSingleIdentifier($schemaName).'.'.$this->connection->quoteSingleIdentifier($name);

		$this->addSql(sprintf('DROP TABLE IF EXISTS %s', $q('api_connections')));
	}
}
