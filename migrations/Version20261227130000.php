<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;

/**
 * Creates `config_sync_state` storing dual-hash (`source_hash`, `target_hash`)
 * baselines keyed by `(source_label, type, item_key)` for 3-way diff, conflict
 * detection, and unmanaged drift checks.
 */
final class Version20261227130000 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Create config_sync_state table for GitOps and environment sync baselines.';
	}

	public function up(Schema $schema): void
	{
		$schemaName = new ObjectLookupViewBuilder()->resolveSchemaName($this->connection);
		$table = $this->connection->quoteSingleIdentifier($schemaName).'.'.$this->connection->quoteSingleIdentifier('config_sync_state');

		$this->addSql(sprintf(
			<<<'SQL'
				CREATE TABLE IF NOT EXISTS %s (
					id BIGSERIAL PRIMARY KEY,
					source_label VARCHAR(128) NOT NULL,
					type VARCHAR(64) NOT NULL,
					item_key VARCHAR(255) NOT NULL,
					source_hash CHAR(64) NOT NULL,
					target_hash CHAR(64) NOT NULL,
					applied_at TIMESTAMPTZ NOT NULL,
					applied_by VARCHAR(128) NOT NULL,
					CONSTRAINT uniq_config_sync_state_key UNIQUE (source_label, type, item_key)
				)
				SQL,
			$table,
		));
	}

	public function down(Schema $schema): void
	{
		$schemaName = new ObjectLookupViewBuilder()->resolveSchemaName($this->connection);
		$table = $this->connection->quoteSingleIdentifier($schemaName).'.'.$this->connection->quoteSingleIdentifier('config_sync_state');
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s', $table));
	}
}
