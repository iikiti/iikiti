<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;

/**
 * Creates `oauth_clients`, `oauth_authorization_codes`, and `oauth_refresh_tokens`
 * for OAuth 2.1 + PKCE remote MCP client authorization.
 */
final class Version20270101150000 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Create OAuth 2.1 + PKCE tables for remote MCP clients.';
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
					client_id VARCHAR(64) NOT NULL UNIQUE,
					name VARCHAR(120) NOT NULL,
					client_secret_hash VARCHAR(64) DEFAULT NULL,
					redirect_uris JSONB NOT NULL DEFAULT '[]'::jsonb,
					allowed_scopes JSONB NOT NULL DEFAULT '[]'::jsonb,
					channel VARCHAR(16) NOT NULL DEFAULT 'mcp',
					created_by_user_id BIGINT NOT NULL,
					revoked_at TIMESTAMPTZ DEFAULT NULL,
					created_at TIMESTAMPTZ NOT NULL,
					updated_at TIMESTAMPTZ NOT NULL
				)
				SQL,
			$q('oauth_clients'),
		));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_oauth_clients_revoked ON %s (revoked_at)', $q('oauth_clients')));

		$this->addSql(sprintf(
			<<<'SQL'
				CREATE TABLE IF NOT EXISTS %s (
					id BIGSERIAL PRIMARY KEY,
					code_hash VARCHAR(64) NOT NULL UNIQUE,
					client_id VARCHAR(64) NOT NULL,
					user_id BIGINT NOT NULL,
					redirect_uri VARCHAR(512) NOT NULL,
					scopes JSONB NOT NULL DEFAULT '[]'::jsonb,
					sudo_scopes JSONB NOT NULL DEFAULT '[]'::jsonb,
					code_challenge VARCHAR(128) NOT NULL,
					code_challenge_method VARCHAR(16) NOT NULL,
					expires_at TIMESTAMPTZ NOT NULL,
					consumed_at TIMESTAMPTZ DEFAULT NULL,
					created_at TIMESTAMPTZ NOT NULL
				)
				SQL,
			$q('oauth_authorization_codes'),
		));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_oauth_codes_client ON %s (client_id)', $q('oauth_authorization_codes')));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_oauth_codes_expires ON %s (expires_at)', $q('oauth_authorization_codes')));

		$this->addSql(sprintf(
			<<<'SQL'
				CREATE TABLE IF NOT EXISTS %s (
					id BIGSERIAL PRIMARY KEY,
					token_hash VARCHAR(64) NOT NULL UNIQUE,
					client_id VARCHAR(64) NOT NULL,
					api_connection_id BIGINT NOT NULL REFERENCES %s(id) ON DELETE CASCADE,
					user_id BIGINT NOT NULL,
					scopes JSONB NOT NULL DEFAULT '[]'::jsonb,
					expires_at TIMESTAMPTZ NOT NULL,
					revoked_at TIMESTAMPTZ DEFAULT NULL,
					created_at TIMESTAMPTZ NOT NULL
				)
				SQL,
			$q('oauth_refresh_tokens'),
			$q('api_connections'),
		));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_oauth_refresh_client_user ON %s (client_id, user_id)', $q('oauth_refresh_tokens')));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_oauth_refresh_expires ON %s (expires_at)', $q('oauth_refresh_tokens')));
	}

	public function down(Schema $schema): void
	{
		$viewBuilder = new ObjectLookupViewBuilder();
		$schemaName = $viewBuilder->resolveSchemaName($this->connection);
		$q = fn (string $name): string => $this->connection->quoteSingleIdentifier($schemaName).'.'.$this->connection->quoteSingleIdentifier($name);

		$this->addSql(sprintf('DROP TABLE IF EXISTS %s', $q('oauth_refresh_tokens')));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s', $q('oauth_authorization_codes')));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s', $q('oauth_clients')));
	}
}
