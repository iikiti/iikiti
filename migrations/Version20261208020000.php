<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;

final class Version20261208020000 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Create settings_state_meta, settings_revision_heads, and append-only settings_revisions tables with immutability triggers, and widen editor_locks columns for settings namespaces.';
	}

	public function up(Schema $schema): void
	{
		if (!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
			throw new \RuntimeException('Settings platform migration requires PostgreSQL.');
		}

		$s = new ObjectLookupViewBuilder()->resolveSchemaName($this->connection);
		$q = static fn (string $t): string => '' !== $s ? $s.'.'.$t : $t;

		$metaTable = $q('settings_state_meta');
		$headsTable = $q('settings_revision_heads');
		$revTable = $q('settings_revisions');
		$locksTable = $q('editor_locks');

		// Widen editor_locks.context_type and lock_key to accommodate settings:{scope}:{namespace}
		$this->addSql(sprintf(
			'ALTER TABLE IF EXISTS %s ALTER COLUMN context_type TYPE VARCHAR(160), ALTER COLUMN lock_key TYPE VARCHAR(255)',
			$locksTable,
		));

		$this->addSql(sprintf(
			'CREATE TABLE IF NOT EXISTS %s ('.
			'scope VARCHAR(16) NOT NULL, '.
			'target_id BIGINT NOT NULL, '.
			'namespace VARCHAR(128) NOT NULL, '.
			'site_id BIGINT NOT NULL DEFAULT 0, '.
			'version INTEGER NOT NULL DEFAULT 1, '.
			'content_epoch INTEGER NOT NULL DEFAULT 0, '.
			'editing_mode VARCHAR(16) NOT NULL DEFAULT \'inherit\', '.
			'last_captured_hash CHAR(64) DEFAULT NULL, '.
			'last_saved_by BIGINT DEFAULT NULL, '.
			'last_saved_at TIMESTAMPTZ DEFAULT NULL, '.
			'PRIMARY KEY (scope, target_id, namespace), '.
			'CONSTRAINT chk_settings_meta_scope CHECK (scope IN (\'application\', \'site\', \'user\')), '.
			'CONSTRAINT chk_settings_meta_mode CHECK (editing_mode IN (\'inherit\', \'collaborative\', \'exclusive\'))'.
			')',
			$metaTable,
		));

		$this->addSql(sprintf(
			'CREATE TABLE IF NOT EXISTS %s ('.
			'scope VARCHAR(16) NOT NULL, '.
			'target_id BIGINT NOT NULL, '.
			'namespace VARCHAR(128) NOT NULL, '.
			'last_revision_number INTEGER NOT NULL DEFAULT 0, '.
			'PRIMARY KEY (scope, target_id, namespace)'.
			')',
			$headsTable,
		));

		$this->addSql(sprintf(
			'CREATE TABLE IF NOT EXISTS %s ('.
			'id BIGSERIAL PRIMARY KEY, '.
			'site_id BIGINT NOT NULL DEFAULT 0, '.
			'scope VARCHAR(16) NOT NULL, '.
			'target_id BIGINT NOT NULL, '.
			'namespace VARCHAR(128) NOT NULL, '.
			'revision_number INTEGER NOT NULL, '.
			'kind VARCHAR(24) NOT NULL, '.
			'snapshot JSONB NOT NULL, '.
			'content_hash CHAR(64) NOT NULL, '.
			'schema_version SMALLINT NOT NULL DEFAULT 1, '.
			'author_id BIGINT DEFAULT NULL, '.
			'author_label VARCHAR(255) DEFAULT NULL, '.
			'change_note TEXT DEFAULT NULL, '.
			'metadata JSONB DEFAULT NULL, '.
			'created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(), '.
			'CONSTRAINT uq_settings_rev_key UNIQUE (scope, target_id, namespace, revision_number)'.
			')',
			$revTable,
		));

		$this->addSql(sprintf(
			'CREATE INDEX IF NOT EXISTS idx_settings_rev_lookup ON %s (scope, target_id, namespace, revision_number DESC)',
			$revTable,
		));
		$this->addSql(sprintf(
			'CREATE INDEX IF NOT EXISTS idx_settings_rev_site_ns ON %s (site_id, namespace, created_at DESC)',
			$revTable,
		));
		$this->addSql(sprintf(
			'CREATE INDEX IF NOT EXISTS idx_settings_rev_autosave_prune ON %s (site_id, created_at) WHERE kind = \'autosave\'',
			$revTable,
		));

		$fnName = $q('iikiti_settings_revisions_guard');
		$this->addSql(sprintf(
			<<<'SQL'
				CREATE OR REPLACE FUNCTION %s() RETURNS trigger LANGUAGE plpgsql AS $$
				BEGIN
					IF TG_OP = 'UPDATE' THEN
						IF NEW.id IS NOT DISTINCT FROM OLD.id
						   AND NEW.site_id IS NOT DISTINCT FROM OLD.site_id
						   AND NEW.scope IS NOT DISTINCT FROM OLD.scope
						   AND NEW.target_id IS NOT DISTINCT FROM OLD.target_id
						   AND NEW.namespace IS NOT DISTINCT FROM OLD.namespace
						   AND NEW.revision_number IS NOT DISTINCT FROM OLD.revision_number
						   AND NEW.kind IS NOT DISTINCT FROM OLD.kind
						   AND NEW.snapshot IS NOT DISTINCT FROM OLD.snapshot
						   AND NEW.content_hash IS NOT DISTINCT FROM OLD.content_hash
						   AND NEW.schema_version IS NOT DISTINCT FROM OLD.schema_version
						   AND NEW.change_note IS NOT DISTINCT FROM OLD.change_note
						   AND NEW.metadata IS NOT DISTINCT FROM OLD.metadata
						   AND NEW.created_at IS NOT DISTINCT FROM OLD.created_at
						   AND NEW.author_id IS NULL
						   AND NEW.author_label IS NULL
						THEN
							RETURN NEW;
						END IF;
						RAISE EXCEPTION 'settings_revisions rows are immutable (only author redaction is permitted)';
					END IF;

					IF TG_OP = 'DELETE' THEN
						IF OLD.kind = 'autosave' THEN
							RETURN OLD;
						END IF;
						IF NOT EXISTS (
							SELECT 1 FROM %s m
							WHERE m.scope = OLD.scope AND m.target_id = OLD.target_id AND m.namespace = OLD.namespace
						) THEN
							RETURN OLD;
						END IF;
						RAISE EXCEPTION 'settings_revisions rows are append-only (only autosave pruning or parent deletion is permitted)';
					END IF;

					RETURN NULL;
				END;
				$$
				SQL,
			$fnName,
			$metaTable,
		));

		$this->addSql(sprintf('DROP TRIGGER IF EXISTS trg_settings_revisions_guard ON %s', $revTable));
		$this->addSql(sprintf(
			'CREATE TRIGGER trg_settings_revisions_guard BEFORE UPDATE OR DELETE ON %s FOR EACH ROW EXECUTE FUNCTION %s()',
			$revTable,
			$fnName,
		));
	}

	public function down(Schema $schema): void
	{
		$s = new ObjectLookupViewBuilder()->resolveSchemaName($this->connection);
		$q = static fn (string $t): string => '' !== $s ? $s.'.'.$t : $t;

		$this->addSql(sprintf('DROP TRIGGER IF EXISTS trg_settings_revisions_guard ON %s', $q('settings_revisions')));
		$this->addSql(sprintf('DROP FUNCTION IF EXISTS %s()', $q('iikiti_settings_revisions_guard')));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s', $q('settings_revisions')));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s', $q('settings_revision_heads')));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s', $q('settings_state_meta')));
	}
}
