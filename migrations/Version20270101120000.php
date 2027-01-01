<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;

/**
 * Adds `site_deployment_mode` to `objects` (refreshing `object_lookup` view/triggers)
 * and creates standalone operational tables for Distributed Control Plane & Remote Site Runtimes.
 */
final class Version20270101120000 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Add site_deployment_mode STI column and create Control Plane / Site Runtime tables.';
	}

	public function up(Schema $schema): void
	{
		$viewBuilder = new ObjectLookupViewBuilder();
		$schemaName = $viewBuilder->resolveSchemaName($this->connection);
		$q = fn (string $name): string => $this->connection->quoteSingleIdentifier($schemaName).'.'.$this->connection->quoteSingleIdentifier($name);

		$this->addSql(sprintf('ALTER TABLE %s ADD COLUMN IF NOT EXISTS site_deployment_mode VARCHAR(32) DEFAULT NULL', $q('objects')));

		$objectColumns = $viewBuilder->fetchObjectColumns($this->connection, $schemaName);
		if (!in_array('site_deployment_mode', $objectColumns, true)) {
			$objectColumns[] = 'site_deployment_mode';
		}
		foreach ($viewBuilder->buildRefreshSql($this->connection, $schemaName, $objectColumns) as $statement) {
			$this->addSql($statement);
		}

		// Control Plane tables
		$this->addSql(sprintf(
			<<<'SQL'
				CREATE TABLE IF NOT EXISTS %s (
					id BIGSERIAL PRIMARY KEY,
					site_id BIGINT NOT NULL REFERENCES %s(id) ON DELETE CASCADE,
					site_uuid VARCHAR(36) NOT NULL UNIQUE,
					runtime_uuid VARCHAR(36) NOT NULL UNIQUE,
					base_url VARCHAR(512) NOT NULL,
					ed25519_public_key TEXT NOT NULL,
					previous_ed25519_public_key TEXT DEFAULT NULL,
					x25519_public_key TEXT NOT NULL,
					status VARCHAR(32) NOT NULL DEFAULT 'pending',
					plugin_policy_mode VARCHAR(32) NOT NULL DEFAULT 'managed',
					iikiti_version VARCHAR(64) DEFAULT NULL,
					schema_version VARCHAR(64) DEFAULT NULL,
					last_heartbeat_at TIMESTAMPTZ DEFAULT NULL,
					last_settings_version BIGINT NOT NULL DEFAULT 0,
					last_plugins_hash VARCHAR(64) DEFAULT NULL,
					created_at TIMESTAMPTZ NOT NULL,
					updated_at TIMESTAMPTZ NOT NULL
				)
				SQL,
			$q('cp_site_runtimes'),
			$q('object_identity'),
		));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_cp_site_runtimes_site_id ON %s (site_id)', $q('cp_site_runtimes')));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_cp_site_runtimes_status ON %s (status)', $q('cp_site_runtimes')));

		$this->addSql(sprintf(
			<<<'SQL'
				CREATE TABLE IF NOT EXISTS %s (
					id BIGSERIAL PRIMARY KEY,
					site_id BIGINT NOT NULL REFERENCES %s(id) ON DELETE CASCADE,
					token_hash VARCHAR(64) NOT NULL UNIQUE,
					expires_at TIMESTAMPTZ NOT NULL,
					consumed_at TIMESTAMPTZ DEFAULT NULL,
					created_by_user_id BIGINT DEFAULT NULL REFERENCES %s(id) ON DELETE SET NULL,
					created_at TIMESTAMPTZ NOT NULL
				)
				SQL,
			$q('cp_enrollment_tokens'),
			$q('object_identity'),
			$q('object_identity'),
		));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_cp_enrollment_tokens_site_id ON %s (site_id)', $q('cp_enrollment_tokens')));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_cp_enrollment_tokens_expires_at ON %s (expires_at)', $q('cp_enrollment_tokens')));

		$this->addSql(sprintf(
			<<<'SQL'
				CREATE TABLE IF NOT EXISTS %s (
					id VARCHAR(36) PRIMARY KEY,
					runtime_id BIGINT NOT NULL REFERENCES %s(id) ON DELETE CASCADE,
					command_type VARCHAR(64) NOT NULL,
					payload_json JSONB NOT NULL,
					status VARCHAR(32) NOT NULL DEFAULT 'pending',
					attempt_count INT NOT NULL DEFAULT 0,
					next_retry_at TIMESTAMPTZ DEFAULT NULL,
					last_error TEXT DEFAULT NULL,
					created_at TIMESTAMPTZ NOT NULL,
					acked_at TIMESTAMPTZ DEFAULT NULL
				)
				SQL,
			$q('cp_runtime_commands'),
			$q('cp_site_runtimes'),
		));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_cp_runtime_commands_dispatch ON %s (status, next_retry_at)', $q('cp_runtime_commands')));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_cp_runtime_commands_runtime_id ON %s (runtime_id)', $q('cp_runtime_commands')));

		$this->addSql(sprintf(
			<<<'SQL'
				CREATE TABLE IF NOT EXISTS %s (
					id BIGSERIAL PRIMARY KEY,
					site_id BIGINT NOT NULL REFERENCES %s(id) ON DELETE CASCADE,
					plugin_slug VARCHAR(128) NOT NULL,
					desired_state VARCHAR(32) NOT NULL,
					pinned_version VARCHAR(64) DEFAULT NULL,
					config_override_json JSONB DEFAULT NULL,
					updated_at TIMESTAMPTZ NOT NULL,
					UNIQUE (site_id, plugin_slug)
				)
				SQL,
			$q('cp_site_plugin_policies'),
			$q('object_identity'),
		));

		$this->addSql(sprintf(
			<<<'SQL'
				CREATE TABLE IF NOT EXISTS %s (
					code_hash VARCHAR(64) PRIMARY KEY,
					runtime_uuid VARCHAR(36) NOT NULL,
					state_hash VARCHAR(64) NOT NULL,
					user_uuid VARCHAR(36) NOT NULL,
					user_email VARCHAR(255) NOT NULL,
					display_name VARCHAR(255) NOT NULL,
					site_roles_json JSONB NOT NULL,
					expires_at TIMESTAMPTZ NOT NULL,
					consumed_at TIMESTAMPTZ DEFAULT NULL
				)
				SQL,
			$q('cp_sso_handoff_codes'),
		));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_cp_sso_handoff_codes_expires_at ON %s (expires_at)', $q('cp_sso_handoff_codes')));

		// Site Runtime tables
		$this->addSql(sprintf(
			<<<'SQL'
				CREATE TABLE IF NOT EXISTS %s (
					id INT PRIMARY KEY DEFAULT 1 CHECK (id = 1),
					control_plane_url VARCHAR(512) NOT NULL,
					control_plane_public_keys_json JSONB NOT NULL,
					site_uuid VARCHAR(36) NOT NULL,
					runtime_uuid VARCHAR(36) NOT NULL,
					runtime_ed25519_public_key TEXT NOT NULL,
					runtime_x25519_public_key TEXT NOT NULL,
					runtime_private_keys_sealed TEXT NOT NULL,
					plugin_policy_mode VARCHAR(32) NOT NULL DEFAULT 'managed',
					last_heartbeat_at TIMESTAMPTZ DEFAULT NULL,
					last_settings_version BIGINT NOT NULL DEFAULT 0,
					enrolled_at TIMESTAMPTZ NOT NULL
				)
				SQL,
			$q('runtime_control_plane_link'),
		));

		$this->addSql(sprintf(
			<<<'SQL'
				CREATE TABLE IF NOT EXISTS %s (
					namespace VARCHAR(128) PRIMARY KEY,
					payload_json JSONB NOT NULL,
					sealed_secrets_json JSONB NOT NULL DEFAULT '{}'::jsonb,
					projection_version BIGINT NOT NULL,
					source_etag VARCHAR(128) NOT NULL,
					synced_at TIMESTAMPTZ NOT NULL
				)
				SQL,
			$q('runtime_projected_settings'),
		));

		$this->addSql(sprintf(
			<<<'SQL'
				CREATE TABLE IF NOT EXISTS %s (
					command_id VARCHAR(36) PRIMARY KEY,
					command_type VARCHAR(64) NOT NULL,
					status VARCHAR(32) NOT NULL,
					processed_at TIMESTAMPTZ NOT NULL,
					expires_at TIMESTAMPTZ NOT NULL
				)
				SQL,
			$q('runtime_command_receipts'),
		));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_runtime_command_receipts_expires_at ON %s (expires_at)', $q('runtime_command_receipts')));

		$this->addSql(sprintf(
			<<<'SQL'
				CREATE TABLE IF NOT EXISTS %s (
					nonce_hash VARCHAR(64) PRIMARY KEY,
					expires_at TIMESTAMPTZ NOT NULL
				)
				SQL,
			$q('runtime_request_nonces'),
		));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_runtime_request_nonces_expires_at ON %s (expires_at)', $q('runtime_request_nonces')));

		$this->addSql(sprintf(
			<<<'SQL'
				CREATE TABLE IF NOT EXISTS %s (
					jti_hash VARCHAR(64) PRIMARY KEY,
					expires_at TIMESTAMPTZ NOT NULL
				)
				SQL,
			$q('runtime_sso_nonces'),
		));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_runtime_sso_nonces_expires_at ON %s (expires_at)', $q('runtime_sso_nonces')));
	}

	public function down(Schema $schema): void
	{
		$viewBuilder = new ObjectLookupViewBuilder();
		$schemaName = $viewBuilder->resolveSchemaName($this->connection);
		$q = fn (string $name): string => $this->connection->quoteSingleIdentifier($schemaName).'.'.$this->connection->quoteSingleIdentifier($name);

		foreach ([
			'runtime_sso_nonces',
			'runtime_request_nonces',
			'runtime_command_receipts',
			'runtime_projected_settings',
			'runtime_control_plane_link',
			'cp_sso_handoff_codes',
			'cp_site_plugin_policies',
			'cp_runtime_commands',
			'cp_enrollment_tokens',
			'cp_site_runtimes',
		] as $table) {
			$this->addSql(sprintf('DROP TABLE IF EXISTS %s', $q($table)));
		}

		$objectColumns = array_values(array_filter(
			$viewBuilder->fetchObjectColumns($this->connection, $schemaName),
			static fn (string $column): bool => 'site_deployment_mode' !== $column,
		));
		// Refresh object_lookup view BEFORE dropping column from objects so
		// PostgreSQL does not fail with SQLSTATE[2BP01] dependent objects.
		foreach ($viewBuilder->buildRefreshSql($this->connection, $schemaName, $objectColumns) as $statement) {
			$this->addSql($statement);
		}
		$this->addSql(sprintf('ALTER TABLE %s DROP COLUMN IF EXISTS site_deployment_mode', $q('objects')));
	}
}
