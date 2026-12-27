<?php

declare(strict_types=1);

namespace iikiti\Extension\Translation\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261228000001 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Create iikiti-translation standalone tables (locale states, translation memory with pg_trgm, glossary, connector bindings, external syncs).';
	}

	public function up(Schema $schema): void
	{
		$s = $this->resolveSchema();
		$states = $s.'.'.$this->connection->quoteSingleIdentifier('translation_locale_states');
		$tm = $s.'.'.$this->connection->quoteSingleIdentifier('translation_memory_entries');
		$glossary = $s.'.'.$this->connection->quoteSingleIdentifier('translation_glossary_terms');
		$bindings = $s.'.'.$this->connection->quoteSingleIdentifier('translation_connector_bindings');
		$syncs = $s.'.'.$this->connection->quoteSingleIdentifier('translation_external_syncs');

		$this->addSql('CREATE EXTENSION IF NOT EXISTS pg_trgm');

		$this->addSql(sprintf(<<<'SQL'
			CREATE TABLE IF NOT EXISTS %s (
				id BIGSERIAL PRIMARY KEY,
				site_id BIGINT NOT NULL,
				object_type VARCHAR(64) NOT NULL,
				object_id BIGINT NOT NULL,
				locale VARCHAR(35) NOT NULL,
				source_locale VARCHAR(35) NOT NULL,
				source_revision_number INTEGER DEFAULT NULL,
				source_content_hash VARCHAR(64) NOT NULL,
				source_published_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL,
				translated_revision_number INTEGER DEFAULT NULL,
				translated_source_hash VARCHAR(64) DEFAULT NULL,
				translated_updated_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL,
				translated_published_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL,
				status VARCHAR(24) NOT NULL DEFAULT 'missing',
				coverage_pct SMALLINT NOT NULL DEFAULT 0,
				total_units INTEGER NOT NULL DEFAULT 0,
				translated_units INTEGER NOT NULL DEFAULT 0,
				ai_generated BOOLEAN NOT NULL DEFAULT FALSE,
				last_job_id BIGINT DEFAULT NULL,
				updated_at TIMESTAMP(0) WITH TIME ZONE NOT NULL,
				CONSTRAINT uniq_translation_locale_state UNIQUE (site_id, object_type, object_id, locale)
			)
			SQL, $states));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_translation_states_site_status_locale ON %s (site_id, status, locale)', $states));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_translation_states_site_object ON %s (site_id, object_type, object_id)', $states));

		$this->addSql(sprintf(<<<'SQL'
			CREATE TABLE IF NOT EXISTS %s (
				id BIGSERIAL PRIMARY KEY,
				site_id BIGINT NOT NULL,
				source_locale VARCHAR(35) NOT NULL,
				target_locale VARCHAR(35) NOT NULL,
				source_hash VARCHAR(64) NOT NULL,
				context_key VARCHAR(128) NOT NULL DEFAULT '',
				source_text TEXT NOT NULL,
				target_text TEXT NOT NULL,
				origin VARCHAR(24) NOT NULL DEFAULT 'human',
				quality_score SMALLINT NOT NULL DEFAULT 100,
				usage_count INTEGER NOT NULL DEFAULT 0,
				created_by_id BIGINT DEFAULT NULL,
				created_at TIMESTAMP(0) WITH TIME ZONE NOT NULL,
				updated_at TIMESTAMP(0) WITH TIME ZONE NOT NULL,
				CONSTRAINT uniq_translation_memory_entry UNIQUE (site_id, source_locale, target_locale, source_hash, context_key)
			)
			SQL, $tm));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_translation_tm_exact ON %s (site_id, source_locale, target_locale, source_hash)', $tm));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_translation_tm_trgm ON %s USING gin (source_text gin_trgm_ops)', $tm));

		$this->addSql(sprintf(<<<'SQL'
			CREATE TABLE IF NOT EXISTS %s (
				id BIGSERIAL PRIMARY KEY,
				site_id BIGINT NOT NULL,
				source_locale VARCHAR(35) NOT NULL,
				target_locale VARCHAR(35) NOT NULL DEFAULT '',
				source_term VARCHAR(160) NOT NULL,
				normalized_term VARCHAR(160) NOT NULL,
				target_term VARCHAR(160) DEFAULT NULL,
				do_not_translate BOOLEAN NOT NULL DEFAULT FALSE,
				case_sensitive BOOLEAN NOT NULL DEFAULT FALSE,
				notes VARCHAR(300) NOT NULL DEFAULT '',
				updated_at TIMESTAMP(0) WITH TIME ZONE NOT NULL,
				CONSTRAINT uniq_translation_glossary_term UNIQUE (site_id, source_locale, target_locale, normalized_term)
			)
			SQL, $glossary));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_translation_glossary_lookup ON %s (site_id, source_locale, target_locale)', $glossary));

		$this->addSql(sprintf(<<<'SQL'
			CREATE TABLE IF NOT EXISTS %s (
				id BIGSERIAL PRIMARY KEY,
				site_id BIGINT NOT NULL,
				connector_key VARCHAR(64) NOT NULL,
				connected_account_id BIGINT NOT NULL,
				enabled BOOLEAN NOT NULL DEFAULT FALSE,
				config_json JSON NOT NULL,
				webhook_secret_ref VARCHAR(128) DEFAULT NULL,
				last_synced_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL,
				last_error TEXT DEFAULT NULL,
				updated_at TIMESTAMP(0) WITH TIME ZONE NOT NULL,
				CONSTRAINT uniq_translation_connector_binding UNIQUE (site_id, connector_key)
			)
			SQL, $bindings));

		$this->addSql(sprintf(<<<'SQL'
			CREATE TABLE IF NOT EXISTS %s (
				id BIGSERIAL PRIMARY KEY,
				site_id BIGINT NOT NULL,
				connector_key VARCHAR(64) NOT NULL,
				translation_job_id BIGINT DEFAULT NULL,
				object_type VARCHAR(64) NOT NULL,
				object_id BIGINT NOT NULL,
				source_locale VARCHAR(35) NOT NULL,
				target_locale VARCHAR(35) NOT NULL,
				external_ref VARCHAR(255) NOT NULL,
				source_hash VARCHAR(64) NOT NULL,
				state VARCHAR(24) NOT NULL DEFAULT 'pushed',
				last_error TEXT DEFAULT NULL,
				created_at TIMESTAMP(0) WITH TIME ZONE NOT NULL,
				updated_at TIMESTAMP(0) WITH TIME ZONE NOT NULL
			)
			SQL, $syncs));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_translation_syncs_state ON %s (site_id, connector_key, state)', $syncs));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_translation_syncs_ref ON %s (site_id, external_ref)', $syncs));
	}

	public function down(Schema $schema): void
	{
		$s = $this->resolveSchema();
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s.%s', $s, $this->connection->quoteSingleIdentifier('translation_external_syncs')));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s.%s', $s, $this->connection->quoteSingleIdentifier('translation_connector_bindings')));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s.%s', $s, $this->connection->quoteSingleIdentifier('translation_glossary_terms')));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s.%s', $s, $this->connection->quoteSingleIdentifier('translation_memory_entries')));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s.%s', $s, $this->connection->quoteSingleIdentifier('translation_locale_states')));
	}

	private function resolveSchema(): string
	{
		$schemaName = $_ENV['DB_SCHEMA'] ?? $_SERVER['DB_SCHEMA'] ?? getenv('DB_SCHEMA');
		if (!is_string($schemaName) || '' === $schemaName || 1 !== preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $schemaName)) {
			throw new \RuntimeException('DB_SCHEMA must be configured as a simple PostgreSQL schema identifier.');
		}

		return $this->connection->quoteSingleIdentifier($schemaName);
	}
}
