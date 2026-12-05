<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Migrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;

final class Version20261206070000 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Add form_confirmations, ajax_enabled, conditions on rules/bindings, failure_alert_config, and progressive cooldown/permanent-failure columns on delivery logs.';
	}

	public function up(Schema $schema): void
	{
		if (!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
			throw new \RuntimeException('iikiti-forms extensions migration requires PostgreSQL.');
		}
		$s = (new ObjectLookupViewBuilder())->resolveSchemaName($this->connection);
		$q = static fn (string $t): string => '' !== $s ? $s.'.'.$t : $t;

		$this->addSql(sprintf('ALTER TABLE %s ADD COLUMN IF NOT EXISTS ajax_enabled BOOLEAN NOT NULL DEFAULT TRUE', $q('form_definitions')));
		$this->addSql(sprintf('ALTER TABLE %s ADD COLUMN IF NOT EXISTS failure_alert_config JSONB NOT NULL DEFAULT \'{}\'::jsonb', $q('form_site_settings')));

		$this->addSql(sprintf(
			'CREATE TABLE IF NOT EXISTS %s ('.
			'id BIGSERIAL PRIMARY KEY, '.
			'site_id BIGINT NOT NULL, '.
			'form_id BIGINT NOT NULL REFERENCES %s (id) ON DELETE CASCADE, '.
			'name VARCHAR(160) NOT NULL, '.
			'is_default BOOLEAN NOT NULL DEFAULT FALSE, '.
			'enabled BOOLEAN NOT NULL DEFAULT TRUE, '.
			'priority INTEGER NOT NULL DEFAULT 100, '.
			'mode VARCHAR(16) NOT NULL DEFAULT \'message\', '.
			'message TEXT DEFAULT \'Thank you for your submission.\', '.
			'redirect_url VARCHAR(2048) DEFAULT NULL, '.
			'redirect_page_id BIGINT DEFAULT NULL, '.
			'pass_query_params JSONB NOT NULL DEFAULT \'{}\'::jsonb, '.
			'conditions JSONB NOT NULL DEFAULT \'{}\'::jsonb, '.
			'created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(), '.
			'updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()'.
			')',
			$q('form_confirmations'),
			$q('form_definitions'),
		));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_fc_form_order ON %s (form_id, enabled, is_default, priority ASC)', $q('form_confirmations')));

		foreach (['form_notification_rules', 'form_notification_assignments', 'form_webhook_bindings', 'form_integration_rules', 'form_integration_assignments'] as $tbl) {
			$this->addSql(sprintf('ALTER TABLE %s ADD COLUMN IF NOT EXISTS conditions JSONB NOT NULL DEFAULT \'{}\'::jsonb', $q($tbl)));
		}

		foreach (['form_notification_deliveries', 'form_integration_deliveries'] as $del) {
			$this->addSql(sprintf('ALTER TABLE %s ADD COLUMN IF NOT EXISTS payload_snapshot JSONB DEFAULT NULL', $q($del)));
			$this->addSql(sprintf('ALTER TABLE %s ADD COLUMN IF NOT EXISTS cooldown_until TIMESTAMPTZ DEFAULT NULL', $q($del)));
			$this->addSql(sprintf('ALTER TABLE %s ADD COLUMN IF NOT EXISTS last_manual_resend_at TIMESTAMPTZ DEFAULT NULL', $q($del)));
			$this->addSql(sprintf('ALTER TABLE %s ADD COLUMN IF NOT EXISTS permanently_failed_at TIMESTAMPTZ DEFAULT NULL', $q($del)));
		}
	}

	public function down(Schema $schema): void
	{
		$s = (new ObjectLookupViewBuilder())->resolveSchemaName($this->connection);
		$q = static fn (string $t): string => '' !== $s ? $s.'.'.$t : $t;
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s', $q('form_confirmations')));
	}
}
