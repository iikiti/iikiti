<?php

declare(strict_types=1);

namespace iikiti\Extension\FormsAnalytics\Migrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;

final class Version20261206050000 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Create form_analytics_rules and form_analytics_assignments tables for iikiti-forms-analytics.';
	}

	public function up(Schema $schema): void
	{
		if (!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
			throw new \RuntimeException('iikiti-forms-analytics migration requires PostgreSQL.');
		}
		$s = (new ObjectLookupViewBuilder())->resolveSchemaName($this->connection);
		$q = static fn (string $t): string => '' !== $s ? $s.'.'.$t : $t;

		$this->addSql(sprintf(
			'CREATE TABLE IF NOT EXISTS %s ('.
			'id BIGSERIAL PRIMARY KEY, '.
			'site_id BIGINT NOT NULL, '.
			'scope VARCHAR(16) NOT NULL DEFAULT \'local\', '.
			'owner_form_id BIGINT DEFAULT NULL, '.
			'connected_account_site_link_id BIGINT DEFAULT NULL, '.
			'name VARCHAR(160) NOT NULL, '.
			'provider VARCHAR(32) NOT NULL DEFAULT \'ga4\', '.
			'enabled BOOLEAN NOT NULL DEFAULT TRUE, '.
			'auto_assign_new_forms BOOLEAN NOT NULL DEFAULT FALSE, '.
			'require_consent BOOLEAN NOT NULL DEFAULT TRUE, '.
			'event_mappings JSONB NOT NULL DEFAULT \'[]\'::jsonb, '.
			'created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(), '.
			'updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()'.
			')',
			$q('form_analytics_rules'),
		));

		$this->addSql(sprintf(
			'CREATE TABLE IF NOT EXISTS %s ('.
			'id BIGSERIAL PRIMARY KEY, '.
			'site_id BIGINT NOT NULL, '.
			'form_id BIGINT NOT NULL, '.
			'rule_id BIGINT NOT NULL REFERENCES %s (id) ON DELETE CASCADE, '.
			'enabled BOOLEAN NOT NULL DEFAULT TRUE, '.
			'overrides JSONB NOT NULL DEFAULT \'{}\'::jsonb, '.
			'created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(), '.
			'updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW(), '.
			'CONSTRAINT uq_faa_form_rule UNIQUE (form_id, rule_id)'.
			')',
			$q('form_analytics_assignments'),
			$q('form_analytics_rules'),
		));
	}

	public function down(Schema $schema): void
	{
		$s = (new ObjectLookupViewBuilder())->resolveSchemaName($this->connection);
		$q = static fn (string $t): string => '' !== $s ? $s.'.'.$t : $t;
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s', $q('form_analytics_assignments')));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s', $q('form_analytics_rules')));
	}
}
