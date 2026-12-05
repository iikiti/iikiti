<?php

declare(strict_types=1);

namespace iikiti\Extension\MarketingAttribution\Migrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;

final class Version20261206090000 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Create attribution_site_configs and attribution_parameters tables for iikiti-marketing-attribution.';
	}

	public function up(Schema $schema): void
	{
		if (!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
			throw new \RuntimeException('iikiti-marketing-attribution migration requires PostgreSQL.');
		}
		$s = (new ObjectLookupViewBuilder())->resolveSchemaName($this->connection);
		$q = static fn (string $t): string => '' !== $s ? $s.'.'.$t : $t;

		$this->addSql(sprintf(
			'CREATE TABLE IF NOT EXISTS %s ('.
			'id BIGSERIAL PRIMARY KEY, '.
			'site_id BIGINT NOT NULL UNIQUE, '.
			'enabled BOOLEAN NOT NULL DEFAULT TRUE, '.
			'ttl_days SMALLINT NOT NULL DEFAULT 30, '.
			'attribution_model VARCHAR(16) NOT NULL DEFAULT \'first_touch\', '.
			'consent_category VARCHAR(32) NOT NULL DEFAULT \'marketing\', '.
			'require_consent BOOLEAN NOT NULL DEFAULT TRUE, '.
			'updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()'.
			')',
			$q('attribution_site_configs'),
		));

		$this->addSql(sprintf(
			'CREATE TABLE IF NOT EXISTS %s ('.
			'id BIGSERIAL PRIMARY KEY, '.
			'site_id BIGINT NOT NULL, '.
			'param_key VARCHAR(64) NOT NULL, '.
			'label VARCHAR(120) NOT NULL, '.
			'category VARCHAR(24) NOT NULL DEFAULT \'custom\', '.
			'is_builtin BOOLEAN NOT NULL DEFAULT FALSE, '.
			'enabled BOOLEAN NOT NULL DEFAULT TRUE, '.
			'created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(), '.
			'updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW(), '.
			'CONSTRAINT uq_ap_site_key UNIQUE (site_id, param_key)'.
			')',
			$q('attribution_parameters'),
		));
	}

	public function down(Schema $schema): void
	{
		$s = (new ObjectLookupViewBuilder())->resolveSchemaName($this->connection);
		$q = static fn (string $t): string => '' !== $s ? $s.'.'.$t : $t;
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s', $q('attribution_parameters')));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s', $q('attribution_site_configs')));
	}
}
