<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;

/**
 * Creates tables for `iikiti-sync`: remotes, policies, transactional `sync_change_log`
 * with `xid8` horizon ordering, watermarks, fencing-token leases, conflict quarantine,
 * tombstones, and debounced pending events.
 */
final class Version20261227131000 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Create iikiti-sync tables for promotion, leases, xid8 change log, conflicts, and tombstones.';
	}

	public function up(Schema $schema): void
	{
		$schemaName = new ObjectLookupViewBuilder()->resolveSchemaName($this->connection);
		$q = fn (string $name): string => $this->connection->quoteSingleIdentifier($schemaName).'.'.$this->connection->quoteSingleIdentifier($name);

		$this->addSql(sprintf(
			<<<'SQL'
				CREATE TABLE IF NOT EXISTS %s (
					id BIGSERIAL PRIMARY KEY,
					label VARCHAR(64) NOT NULL UNIQUE,
					instance_id VARCHAR(64) NOT NULL,
					base_url VARCHAR(512) NOT NULL,
					credential_ciphertext TEXT NOT NULL,
					credential_key_id VARCHAR(64) DEFAULT NULL,
					enabled BOOLEAN NOT NULL DEFAULT TRUE,
					created_at TIMESTAMPTZ NOT NULL,
					updated_at TIMESTAMPTZ NOT NULL
				)
				SQL,
			$q('sync_remotes'),
		));

		$this->addSql(sprintf(
			<<<'SQL'
				CREATE TABLE IF NOT EXISTS %s (
					id BIGSERIAL PRIMARY KEY,
					name VARCHAR(128) NOT NULL UNIQUE,
					remote_id BIGINT NOT NULL REFERENCES %s(id) ON DELETE CASCADE,
					site_uuid VARCHAR(36) DEFAULT NULL,
					direction VARCHAR(16) NOT NULL,
					role VARCHAR(16) NOT NULL DEFAULT 'coordinator',
					accepts_inbound_push BOOLEAN NOT NULL DEFAULT FALSE,
					publish_on_sync BOOLEAN NOT NULL DEFAULT FALSE,
					trigger_mode VARCHAR(16) NOT NULL DEFAULT 'scheduled',
					cron_expression VARCHAR(64) DEFAULT NULL,
					debounce_seconds INT NOT NULL DEFAULT 30,
					resource_types JSONB NOT NULL,
					content_filter JSONB NOT NULL DEFAULT '{}'::jsonb,
					conflict_policy VARCHAR(32) NOT NULL DEFAULT 'quarantine',
					peer_priority_rank INT NOT NULL DEFAULT 100,
					propagate_deletes BOOLEAN NOT NULL DEFAULT FALSE,
					max_changes_per_run INT NOT NULL DEFAULT 500,
					max_deletes_per_run INT NOT NULL DEFAULT 25,
					consecutive_errors INT NOT NULL DEFAULT 0,
					enabled BOOLEAN NOT NULL DEFAULT TRUE,
					paused_reason VARCHAR(512) DEFAULT NULL,
					last_synced_at TIMESTAMPTZ DEFAULT NULL,
					created_at TIMESTAMPTZ NOT NULL,
					updated_at TIMESTAMPTZ NOT NULL
				)
				SQL,
			$q('sync_policies'),
			$q('sync_remotes'),
		));

		$this->addSql(sprintf(
			<<<'SQL'
				CREATE TABLE IF NOT EXISTS %s (
					seq BIGSERIAL NOT NULL,
					xact_id XID8 NOT NULL DEFAULT pg_current_xact_id(),
					type VARCHAR(64) NOT NULL,
					item_key VARCHAR(255) NOT NULL,
					site_key VARCHAR(64) NOT NULL DEFAULT 'global',
					op VARCHAR(16) NOT NULL,
					payload_hash CHAR(64) DEFAULT NULL,
					origin_instance_id VARCHAR(64) NOT NULL,
					visited_instance_ids JSONB NOT NULL DEFAULT '[]'::jsonb,
					sync_correlation_id VARCHAR(64) DEFAULT NULL,
					recorded_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
					PRIMARY KEY (xact_id, seq)
				)
				SQL,
			$q('sync_change_log'),
		));

		$this->addSql(sprintf(
			<<<'SQL'
				CREATE TABLE IF NOT EXISTS %s (
					policy_id BIGINT NOT NULL REFERENCES %s(id) ON DELETE CASCADE,
					direction VARCHAR(16) NOT NULL,
					horizon_xid XID8 NOT NULL,
					updated_at TIMESTAMPTZ NOT NULL,
					PRIMARY KEY (policy_id, direction)
				)
				SQL,
			$q('sync_watermarks'),
			$q('sync_policies'),
		));

		$this->addSql(sprintf(
			<<<'SQL'
				CREATE TABLE IF NOT EXISTS %s (
					peer_instance_id VARCHAR(64) PRIMARY KEY,
					fencing_token BIGSERIAL NOT NULL,
					renewals INT NOT NULL DEFAULT 0,
					expires_at TIMESTAMPTZ NOT NULL,
					updated_at TIMESTAMPTZ NOT NULL
				)
				SQL,
			$q('sync_leases'),
		));

		$this->addSql(sprintf(
			<<<'SQL'
				CREATE TABLE IF NOT EXISTS %s (
					id BIGSERIAL PRIMARY KEY,
					policy_id BIGINT NOT NULL REFERENCES %s(id) ON DELETE CASCADE,
					conflict_kind VARCHAR(32) NOT NULL,
					type VARCHAR(64) NOT NULL,
					item_key VARCHAR(255) NOT NULL,
					site_key VARCHAR(64) NOT NULL DEFAULT 'global',
					base_hash CHAR(64) DEFAULT NULL,
					local_hash CHAR(64) DEFAULT NULL,
					remote_hash CHAR(64) DEFAULT NULL,
					local_snapshot JSONB DEFAULT NULL,
					remote_snapshot JSONB DEFAULT NULL,
					status VARCHAR(16) NOT NULL DEFAULT 'open',
					resolved_winner VARCHAR(16) DEFAULT NULL,
					resolved_by VARCHAR(128) DEFAULT NULL,
					resolved_at TIMESTAMPTZ DEFAULT NULL,
					created_at TIMESTAMPTZ NOT NULL
				)
				SQL,
			$q('sync_conflicts'),
			$q('sync_policies'),
		));

		$this->addSql(sprintf(
			<<<'SQL'
				CREATE TABLE IF NOT EXISTS %s (
					id BIGSERIAL PRIMARY KEY,
					item_uuid VARCHAR(255) NOT NULL,
					type VARCHAR(64) NOT NULL,
					site_key VARCHAR(64) NOT NULL DEFAULT 'global',
					deleted_by_instance_id VARCHAR(64) NOT NULL,
					payload_hash CHAR(64) NOT NULL,
					deleted_at TIMESTAMPTZ NOT NULL,
					expires_at TIMESTAMPTZ NOT NULL,
					CONSTRAINT uniq_sync_tombstone_key UNIQUE (type, item_uuid)
				)
				SQL,
			$q('sync_tombstones'),
		));

		$this->addSql(sprintf(
			<<<'SQL'
				CREATE TABLE IF NOT EXISTS %s (
					id BIGSERIAL PRIMARY KEY,
					type VARCHAR(64) NOT NULL,
					item_key VARCHAR(255) NOT NULL,
					site_key VARCHAR(64) NOT NULL DEFAULT 'global',
					origin_instance_id VARCHAR(64) NOT NULL,
					visited_instance_ids JSONB NOT NULL DEFAULT '[]'::jsonb,
					available_at TIMESTAMPTZ NOT NULL,
					created_at TIMESTAMPTZ NOT NULL,
					CONSTRAINT uniq_sync_pending_key UNIQUE (type, item_key)
				)
				SQL,
			$q('sync_pending_events'),
		));
	}

	public function down(Schema $schema): void
	{
		$schemaName = new ObjectLookupViewBuilder()->resolveSchemaName($this->connection);
		$q = fn (string $name): string => $this->connection->quoteSingleIdentifier($schemaName).'.'.$this->connection->quoteSingleIdentifier($name);

		foreach (['sync_pending_events', 'sync_tombstones', 'sync_conflicts', 'sync_leases', 'sync_watermarks', 'sync_change_log', 'sync_policies', 'sync_remotes'] as $table) {
			$this->addSql(sprintf('DROP TABLE IF EXISTS %s', $q($table)));
		}
	}
}
