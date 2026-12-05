<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;

final class Version20261206080000 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Create outbound_channel_registrations and outbound_channel_assignments tables for the global Outbound Registry.';
	}

	public function up(Schema $schema): void
	{
		if (!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
			throw new \RuntimeException('Outbound Registry migration requires PostgreSQL.');
		}
		$s = (new ObjectLookupViewBuilder())->resolveSchemaName($this->connection);
		$q = static fn (string $t): string => '' !== $s ? $s.'.'.$t : $t;

		$this->addSql(sprintf(
			'CREATE TABLE IF NOT EXISTS %s ('.
			'id BIGSERIAL PRIMARY KEY, '.
			'site_id BIGINT NOT NULL DEFAULT 0, '.
			'channel_type VARCHAR(32) NOT NULL, '.
			'plugin_slug VARCHAR(80) NOT NULL, '.
			'external_key VARCHAR(128) NOT NULL, '.
			'name VARCHAR(160) NOT NULL, '.
			'scope VARCHAR(16) NOT NULL DEFAULT \'local\', '.
			'enabled BOOLEAN NOT NULL DEFAULT TRUE, '.
			'provider_key VARCHAR(64) NOT NULL, '.
			'target_summary VARCHAR(255) NOT NULL DEFAULT \'\', '.
			'admin_url VARCHAR(255) DEFAULT NULL, '.
			'last_status VARCHAR(32) DEFAULT NULL, '.
			'updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW(), '.
			'CONSTRAINT uq_ocr_key UNIQUE (site_id, plugin_slug, channel_type, external_key)'.
			')',
			$q('outbound_channel_registrations'),
		));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ocr_site_type ON %s (site_id, channel_type, enabled)', $q('outbound_channel_registrations')));

		$this->addSql(sprintf(
			'CREATE TABLE IF NOT EXISTS %s ('.
			'id BIGSERIAL PRIMARY KEY, '.
			'registration_id BIGINT NOT NULL REFERENCES %s (id) ON DELETE CASCADE, '.
			'site_id BIGINT NOT NULL, '.
			'assigned_to_type VARCHAR(64) NOT NULL, '.
			'assigned_to_id VARCHAR(128) NOT NULL, '.
			'assigned_to_label VARCHAR(200) NOT NULL, '.
			'assigned_to_url VARCHAR(255) DEFAULT NULL, '.
			'enabled BOOLEAN NOT NULL DEFAULT TRUE, '.
			'has_overrides BOOLEAN NOT NULL DEFAULT FALSE, '.
			'updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW(), '.
			'CONSTRAINT uq_oca_reg_target UNIQUE (registration_id, assigned_to_type, assigned_to_id)'.
			')',
			$q('outbound_channel_assignments'),
			$q('outbound_channel_registrations'),
		));
	}

	public function down(Schema $schema): void
	{
		$s = (new ObjectLookupViewBuilder())->resolveSchemaName($this->connection);
		$q = static fn (string $t): string => '' !== $s ? $s.'.'.$t : $t;
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s', $q('outbound_channel_assignments')));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s', $q('outbound_channel_registrations')));
	}
}
