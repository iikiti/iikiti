<?php

declare(strict_types=1);

namespace iikiti\Extension\SsoScim\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261212090000 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Create scim_clients and scim_resources tables for iikiti-sso-scim.';
	}

	public function up(Schema $schema): void
	{
		$clientsTable = $this->table('scim_clients');
		$resourcesTable = $this->table('scim_resources');
		$ssoProvidersTable = $this->table('sso_providers');
		$objectIdentityTable = $this->table('object_identity');

		$this->addSql(sprintf(
			'CREATE TABLE IF NOT EXISTS %s (
				id BIGSERIAL PRIMARY KEY,
				site_id BIGINT NOT NULL DEFAULT 0,
				name VARCHAR(120) NOT NULL,
				sso_provider_id BIGINT DEFAULT NULL REFERENCES %s (id) ON DELETE SET NULL,
				token_hash VARCHAR(64) NOT NULL,
				token_prefix VARCHAR(24) NOT NULL,
				previous_token_hash VARCHAR(64) DEFAULT NULL,
				previous_token_expires_at TIMESTAMPTZ DEFAULT NULL,
				token_last_used_at TIMESTAMPTZ DEFAULT NULL,
				enabled BOOLEAN NOT NULL DEFAULT TRUE,
				allow_user_adoption BOOLEAN NOT NULL DEFAULT FALSE,
				sso_link_mode VARCHAR(32) NOT NULL DEFAULT \'none\',
				default_roles JSONB NOT NULL DEFAULT \'[]\'::jsonb,
				role_mappings JSONB NOT NULL DEFAULT \'[]\'::jsonb,
				allow_privileged_role_mapping BOOLEAN NOT NULL DEFAULT FALSE,
				created_by BIGINT DEFAULT NULL,
				created_at TIMESTAMPTZ NOT NULL,
				updated_at TIMESTAMPTZ NOT NULL,
				CONSTRAINT uniq_scim_client_token_hash UNIQUE (token_hash),
				CONSTRAINT uniq_scim_client_prev_token_hash UNIQUE (previous_token_hash)
			)',
			$clientsTable,
			$ssoProvidersTable,
		));

		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_scim_client_site ON %s (site_id)', $clientsTable));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_scim_client_sso_provider ON %s (sso_provider_id)', $clientsTable));

		$this->addSql(sprintf(
			'CREATE TABLE IF NOT EXISTS %s (
				id BIGSERIAL PRIMARY KEY,
				client_id BIGINT NOT NULL REFERENCES %s (id) ON DELETE CASCADE,
				resource_type VARCHAR(16) NOT NULL,
				scim_id VARCHAR(36) NOT NULL,
				cms_object_id BIGINT NOT NULL REFERENCES %s (id) ON DELETE CASCADE,
				external_id VARCHAR(255) DEFAULT NULL,
				owns_object BOOLEAN NOT NULL DEFAULT TRUE,
				active BOOLEAN NOT NULL DEFAULT TRUE,
				managed_roles JSONB NOT NULL DEFAULT \'{}\'::jsonb,
				attributes JSONB NOT NULL DEFAULT \'{}\'::jsonb,
				created_at TIMESTAMPTZ NOT NULL,
				updated_at TIMESTAMPTZ NOT NULL,
				CONSTRAINT uniq_scim_resource_scim_id UNIQUE (scim_id),
				CONSTRAINT uniq_scim_resource_client_type_obj UNIQUE (client_id, resource_type, cms_object_id)
			)',
			$resourcesTable,
			$clientsTable,
			$objectIdentityTable,
		));

		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_scim_resource_client_type ON %s (client_id, resource_type)', $resourcesTable));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_scim_resource_cms_object ON %s (cms_object_id)', $resourcesTable));
		$this->addSql(sprintf(
			'CREATE UNIQUE INDEX IF NOT EXISTS uniq_scim_resource_client_type_ext ON %s (client_id, resource_type, external_id) WHERE external_id IS NOT NULL',
			$resourcesTable,
		));
	}

	public function down(Schema $schema): void
	{
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s', $this->table('scim_resources')));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s', $this->table('scim_clients')));
	}

	private function table(string $name): string
	{
		$schema = $_ENV['DB_SCHEMA'] ?? $_SERVER['DB_SCHEMA'] ?? getenv('DB_SCHEMA');
		if (\is_string($schema) && '' !== trim($schema) && 1 === preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', trim($schema))) {
			return sprintf('"%s"."%s"', trim($schema), $name);
		}

		return sprintf('"%s"', $name);
	}
}
