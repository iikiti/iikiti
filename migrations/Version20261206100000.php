<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;

/**
 * Adds connected_account_sync_states for GA4/GTM schema drift tracking,
 * periodic daily checks, and new-event review alerts.
 */
final class Version20261206100000 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Create connected_account_sync_states table for GA4/GTM schema sync and drift alerts.';
	}

	public function up(Schema $schema): void
	{
		$schemaName = new ObjectLookupViewBuilder()->resolveSchemaName($this->connection);
		$table = $schemaName.'.connected_account_sync_states';
		$linksTable = $schemaName.'.connected_account_site_links';

		$this->addSql(sprintf(<<<'SQL'
				CREATE TABLE IF NOT EXISTS %s (
					id BIGSERIAL PRIMARY KEY,
					site_id BIGINT NOT NULL,
					site_link_id BIGINT NOT NULL UNIQUE REFERENCES %s(id) ON DELETE CASCADE,
					provider VARCHAR(64) NOT NULL,
					status VARCHAR(32) NOT NULL DEFAULT 'never_checked',
					missing_count INTEGER NOT NULL DEFAULT 0,
					diff_snapshot JSONB NOT NULL DEFAULT '{}'::jsonb,
					schema_hash VARCHAR(64) NOT NULL DEFAULT '',
					last_checked_at TIMESTAMPTZ DEFAULT NULL,
					last_synced_at TIMESTAMPTZ DEFAULT NULL,
					alert_message TEXT DEFAULT NULL,
					updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
				)
			SQL, $table, $linksTable));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_connected_sync_site_status ON %s (site_id, status)', $table));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_connected_sync_provider ON %s (provider)', $table));
	}

	public function down(Schema $schema): void
	{
		$schemaName = new ObjectLookupViewBuilder()->resolveSchemaName($this->connection);
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s.connected_account_sync_states', $schemaName));
	}
}
