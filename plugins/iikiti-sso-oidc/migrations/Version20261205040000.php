<?php

declare(strict_types=1);

namespace iikiti\Extension\SsoOidc\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261205040000 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Create sso_providers, sso_user_identities, and sso_replay_assertions tables for iikiti-sso-oidc.';
	}

	public function up(Schema $schema): void
	{
		$providersTable = $this->table('sso_providers');
		$identitiesTable = $this->table('sso_user_identities');
		$replaysTable = $this->table('sso_replay_assertions');
		$objectIdentityTable = $this->table('object_identity');

		$this->addSql(sprintf(
			'CREATE TABLE IF NOT EXISTS %s (
				id BIGSERIAL PRIMARY KEY,
				site_id BIGINT NOT NULL DEFAULT 0,
				slug VARCHAR(64) NOT NULL,
				name VARCHAR(120) NOT NULL,
				protocol VARCHAR(16) NOT NULL,
				enabled BOOLEAN NOT NULL DEFAULT FALSE,
				priority INTEGER NOT NULL DEFAULT 100,
				button_label VARCHAR(120) DEFAULT NULL,
				config JSONB NOT NULL DEFAULT \'{}\'::jsonb,
				allow_jit_provisioning BOOLEAN NOT NULL DEFAULT FALSE,
				allow_email_auto_link BOOLEAN NOT NULL DEFAULT FALSE,
				require_verified_email BOOLEAN NOT NULL DEFAULT TRUE,
				mfa_bypass_mode VARCHAR(32) NOT NULL DEFAULT \'when_idp_asserts_mfa\',
				trusted_idp_mfa_values JSONB NOT NULL DEFAULT \'[]\'::jsonb,
				role_mappings JSONB NOT NULL DEFAULT \'[]\'::jsonb,
				default_roles JSONB NOT NULL DEFAULT \'[]\'::jsonb,
				allow_privileged_role_mapping BOOLEAN NOT NULL DEFAULT FALSE,
				created_at TIMESTAMPTZ NOT NULL,
				updated_at TIMESTAMPTZ NOT NULL,
				CONSTRAINT uniq_sso_provider_site_slug UNIQUE (site_id, slug)
			)',
			$providersTable,
		));

		$this->addSql(sprintf(
			'CREATE TABLE IF NOT EXISTS %s (
				id BIGSERIAL PRIMARY KEY,
				provider_id BIGINT NOT NULL REFERENCES %s (id) ON DELETE CASCADE,
				user_id BIGINT NOT NULL REFERENCES %s (id) ON DELETE CASCADE,
				external_subject VARCHAR(255) NOT NULL,
				external_email VARCHAR(320) DEFAULT NULL,
				managed_roles JSONB NOT NULL DEFAULT \'{}\'::jsonb,
				last_login_at TIMESTAMPTZ DEFAULT NULL,
				created_at TIMESTAMPTZ NOT NULL,
				CONSTRAINT uniq_sso_identity_provider_subject UNIQUE (provider_id, external_subject)
			)',
			$identitiesTable,
			$providersTable,
			$objectIdentityTable,
		));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_sso_identity_user ON %s (user_id)', $identitiesTable));

		$this->addSql(sprintf(
			'CREATE TABLE IF NOT EXISTS %s (
				assertion_hash CHAR(64) PRIMARY KEY,
				expires_at TIMESTAMPTZ NOT NULL
			)',
			$replaysTable,
		));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_sso_replay_expires_at ON %s (expires_at)', $replaysTable));
	}

	public function down(Schema $schema): void
	{
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s', $this->table('sso_replay_assertions')));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s', $this->table('sso_user_identities')));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s', $this->table('sso_providers')));
	}

	private function table(string $name): string
	{
		$quotedName = $this->connection->quoteSingleIdentifier($name);
		$schema = $_ENV['DB_SCHEMA'] ?? $_SERVER['DB_SCHEMA'] ?? getenv('DB_SCHEMA');
		if (!\is_string($schema) || '' === trim($schema)) {
			return $quotedName;
		}
		$trimmedSchema = trim($schema);
		if (1 !== preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $trimmedSchema)) {
			throw new \InvalidArgumentException(sprintf('Invalid DB_SCHEMA identifier "%s".', $trimmedSchema));
		}

		return $this->connection->quoteSingleIdentifier($trimmedSchema).'.'.$quotedName;
	}
}
