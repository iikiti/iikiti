<?php

declare(strict_types=1);

namespace iikiti\Extension\FormsPartial\Migrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;

final class Version20261206060000 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Create form_partial_configs and form_partial_submissions tables for iikiti-forms-partial.';
	}

	public function up(Schema $schema): void
	{
		if (!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
			throw new \RuntimeException('iikiti-forms-partial migration requires PostgreSQL.');
		}
		$s = (new ObjectLookupViewBuilder())->resolveSchemaName($this->connection);
		$q = static fn (string $t): string => '' !== $s ? $s.'.'.$t : $t;

		$this->addSql(sprintf(
			'CREATE TABLE IF NOT EXISTS %s ('.
			'id BIGSERIAL PRIMARY KEY, '.
			'site_id BIGINT NOT NULL, '.
			'form_id BIGINT NOT NULL UNIQUE, '.
			'enabled BOOLEAN NOT NULL DEFAULT FALSE, '.
			'capture_interval_seconds SMALLINT NOT NULL DEFAULT 20, '.
			'abandonment_delay_minutes SMALLINT NOT NULL DEFAULT 10, '.
			'required_fields_for_dispatch JSONB NOT NULL DEFAULT \'[]\'::jsonb, '.
			'dispatch_notifications BOOLEAN NOT NULL DEFAULT FALSE, '.
			'dispatch_webhooks BOOLEAN NOT NULL DEFAULT FALSE, '.
			'dispatch_integrations BOOLEAN NOT NULL DEFAULT FALSE, '.
			'partial_retention_hours INTEGER NOT NULL DEFAULT 72, '.
			'updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()'.
			')',
			$q('form_partial_configs'),
		));

		$this->addSql(sprintf(
			'CREATE TABLE IF NOT EXISTS %s ('.
			'id BIGSERIAL PRIMARY KEY, '.
			'site_id BIGINT NOT NULL, '.
			'form_id BIGINT NOT NULL, '.
			'form_slug VARCHAR(120) NOT NULL, '.
			'partial_uuid VARCHAR(40) NOT NULL UNIQUE, '.
			'status VARCHAR(24) NOT NULL DEFAULT \'in_progress\', '.
			'payload JSONB NOT NULL DEFAULT \'{}\'::jsonb, '.
			'completed_submission_id BIGINT DEFAULT NULL, '.
			'ip_hash VARCHAR(64) DEFAULT NULL, '.
			'page_url VARCHAR(2048) DEFAULT NULL, '.
			'locale VARCHAR(32) DEFAULT NULL, '.
			'last_activity_at TIMESTAMPTZ NOT NULL DEFAULT NOW(), '.
			'abandoned_dispatch_at TIMESTAMPTZ DEFAULT NULL, '.
			'dispatched_at TIMESTAMPTZ DEFAULT NULL, '.
			'created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(), '.
			'updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()'.
			')',
			$q('form_partial_submissions'),
		));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_fps_abandon ON %s (status, abandoned_dispatch_at)', $q('form_partial_submissions')));
	}

	public function down(Schema $schema): void
	{
		$s = (new ObjectLookupViewBuilder())->resolveSchemaName($this->connection);
		$q = static fn (string $t): string => '' !== $s ? $s.'.'.$t : $t;
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s', $q('form_partial_submissions')));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s', $q('form_partial_configs')));
	}
}
