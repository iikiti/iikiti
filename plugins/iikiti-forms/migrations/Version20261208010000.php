<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Migrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;

final class Version20261208010000 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Add concurrency/epoch/editing_mode columns to form_definitions and create append-only form_revisions + form_revision_heads with PostgreSQL immutability triggers.';
	}

	public function up(Schema $schema): void
	{
		if (!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
			throw new \RuntimeException('iikiti-forms migration requires PostgreSQL.');
		}

		$s = new ObjectLookupViewBuilder()->resolveSchemaName($this->connection);
		$q = static fn (string $t): string => '' !== $s ? $s.'.'.$t : $t;

		$defTable = $q('form_definitions');
		$headsTable = $q('form_revision_heads');
		$revTable = $q('form_revisions');

		$this->addSql(sprintf('ALTER TABLE %s ADD COLUMN IF NOT EXISTS version INTEGER NOT NULL DEFAULT 1', $defTable));
		$this->addSql(sprintf('ALTER TABLE %s ADD COLUMN IF NOT EXISTS content_epoch INTEGER NOT NULL DEFAULT 0', $defTable));
		$this->addSql(sprintf('ALTER TABLE %s ADD COLUMN IF NOT EXISTS editing_mode VARCHAR(16) NOT NULL DEFAULT \'inherit\' CHECK (editing_mode IN (\'inherit\', \'collaborative\', \'exclusive\'))', $defTable));
		$this->addSql(sprintf('ALTER TABLE %s ADD COLUMN IF NOT EXISTS last_captured_hash CHAR(64) DEFAULT NULL', $defTable));
		$this->addSql(sprintf('ALTER TABLE %s ADD COLUMN IF NOT EXISTS last_saved_by BIGINT DEFAULT NULL', $defTable));
		$this->addSql(sprintf('ALTER TABLE %s ADD COLUMN IF NOT EXISTS last_saved_at TIMESTAMPTZ DEFAULT NULL', $defTable));

		$this->addSql(sprintf(
			'CREATE TABLE IF NOT EXISTS %s ('.
			'form_id BIGINT PRIMARY KEY REFERENCES %s (id) ON DELETE CASCADE, '.
			'last_revision_number INTEGER NOT NULL DEFAULT 0'.
			')',
			$headsTable,
			$defTable,
		));

		$this->addSql(sprintf(
			'CREATE TABLE IF NOT EXISTS %s ('.
			'id BIGSERIAL PRIMARY KEY, '.
			'site_id BIGINT NOT NULL, '.
			'form_id BIGINT NOT NULL REFERENCES %s (id) ON DELETE CASCADE, '.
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
			'CONSTRAINT uq_form_rev_form_num UNIQUE (form_id, revision_number)'.
			')',
			$revTable,
			$defTable,
		));

		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_form_rev_site_form_num ON %s (site_id, form_id, revision_number DESC)', $revTable));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_form_rev_form_created ON %s (form_id, created_at DESC)', $revTable));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_form_rev_autosave_prune ON %s (site_id, created_at) WHERE kind = \'autosave\'', $revTable));

		$fnName = $q('iikiti_form_revisions_guard');
		$this->addSql(sprintf(
			<<<'SQL'
				CREATE OR REPLACE FUNCTION %s() RETURNS trigger LANGUAGE plpgsql AS $$
				BEGIN
					IF TG_OP = 'UPDATE' THEN
						IF NEW.id IS NOT DISTINCT FROM OLD.id
						   AND NEW.site_id IS NOT DISTINCT FROM OLD.site_id
						   AND NEW.form_id IS NOT DISTINCT FROM OLD.form_id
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
						RAISE EXCEPTION 'form_revisions rows are immutable (only author redaction is permitted)';
					END IF;

					IF TG_OP = 'DELETE' THEN
						IF OLD.kind = 'autosave' THEN
							RETURN OLD;
						END IF;
						IF NOT EXISTS (SELECT 1 FROM %s d WHERE d.id = OLD.form_id) THEN
							RETURN OLD;
						END IF;
						RAISE EXCEPTION 'form_revisions rows are append-only (only autosave pruning or parent form deletion is permitted)';
					END IF;

					RETURN NULL;
				END;
				$$
				SQL,
			$fnName,
			$defTable,
		));

		$this->addSql(sprintf('DROP TRIGGER IF EXISTS trg_form_revisions_guard ON %s', $revTable));
		$this->addSql(sprintf(
			'CREATE TRIGGER trg_form_revisions_guard BEFORE UPDATE OR DELETE ON %s FOR EACH ROW EXECUTE FUNCTION %s()',
			$revTable,
			$fnName,
		));
	}

	public function down(Schema $schema): void
	{
		$s = new ObjectLookupViewBuilder()->resolveSchemaName($this->connection);
		$q = static fn (string $t): string => '' !== $s ? $s.'.'.$t : $t;

		$this->addSql(sprintf('DROP TRIGGER IF EXISTS trg_form_revisions_guard ON %s', $q('form_revisions')));
		$this->addSql(sprintf('DROP FUNCTION IF EXISTS %s()', $q('iikiti_form_revisions_guard')));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s', $q('form_revisions')));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s', $q('form_revision_heads')));
		$this->addSql(sprintf(
			'ALTER TABLE %s DROP COLUMN IF EXISTS version, DROP COLUMN IF EXISTS content_epoch, DROP COLUMN IF EXISTS editing_mode, DROP COLUMN IF EXISTS last_captured_hash, DROP COLUMN IF EXISTS last_saved_by, DROP COLUMN IF EXISTS last_saved_at',
			$q('form_definitions'),
		));
	}
}
