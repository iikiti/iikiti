<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentHealth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261227000001 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Create Content Health brand voice style guide, glossary, regulatory claim, and compliance override tables.';
	}

	public function up(Schema $schema): void
	{
		$s = $this->resolveSchema();
		$styleGuides = $s.'.'.$this->connection->quoteSingleIdentifier('content_health_style_guides');
		$glossary = $s.'.'.$this->connection->quoteSingleIdentifier('content_health_glossary_terms');
		$regRules = $s.'.'.$this->connection->quoteSingleIdentifier('content_health_regulatory_rules');
		$overrides = $s.'.'.$this->connection->quoteSingleIdentifier('content_health_compliance_overrides');

		$this->addSql(sprintf(<<<'SQL'
			CREATE TABLE IF NOT EXISTS %s (
				id BIGSERIAL PRIMARY KEY,
				site_id BIGINT NOT NULL,
				locale VARCHAR(16) NOT NULL DEFAULT '',
				brand_voice_summary TEXT NOT NULL DEFAULT '',
				target_audience VARCHAR(255) NOT NULL DEFAULT '',
				formality VARCHAR(24) NOT NULL DEFAULT 'neutral',
				reading_level_target SMALLINT DEFAULT NULL,
				max_sentence_words SMALLINT DEFAULT NULL,
				max_exclamation_per_100_words SMALLINT DEFAULT NULL,
				disallow_all_caps BOOLEAN NOT NULL DEFAULT FALSE,
				passive_voice_max_pct SMALLINT DEFAULT NULL,
				tone_traits JSON NOT NULL,
				dos_list JSON NOT NULL,
				donts_list JSON NOT NULL,
				enabled BOOLEAN NOT NULL DEFAULT TRUE,
				created_at TIMESTAMP(0) WITH TIME ZONE NOT NULL,
				updated_at TIMESTAMP(0) WITH TIME ZONE NOT NULL,
				CONSTRAINT uniq_ch_style_guides_site_locale UNIQUE (site_id, locale)
			)
			SQL, $styleGuides));

		$this->addSql(sprintf(<<<'SQL'
			CREATE TABLE IF NOT EXISTS %s (
				id BIGSERIAL PRIMARY KEY,
				site_id BIGINT NOT NULL,
				locale VARCHAR(16) NOT NULL DEFAULT '',
				phrase VARCHAR(160) NOT NULL,
				normalized_phrase VARCHAR(160) NOT NULL,
				preferred_replacement VARCHAR(160) DEFAULT NULL,
				rule_type VARCHAR(24) NOT NULL DEFAULT 'banned',
				severity VARCHAR(16) NOT NULL DEFAULT 'warning',
				category VARCHAR(32) NOT NULL DEFAULT 'terminology',
				rationale VARCHAR(300) NOT NULL DEFAULT '',
				case_sensitive BOOLEAN NOT NULL DEFAULT FALSE,
				whole_word BOOLEAN NOT NULL DEFAULT TRUE,
				enabled BOOLEAN NOT NULL DEFAULT TRUE,
				created_at TIMESTAMP(0) WITH TIME ZONE NOT NULL,
				updated_at TIMESTAMP(0) WITH TIME ZONE NOT NULL,
				CONSTRAINT uniq_ch_glossary_site_locale_phrase UNIQUE (site_id, locale, normalized_phrase)
			)
			SQL, $glossary));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ch_glossary_site_enabled ON %s (site_id, enabled, locale)', $glossary));

		$this->addSql(sprintf(<<<'SQL'
			CREATE TABLE IF NOT EXISTS %s (
				id BIGSERIAL PRIMARY KEY,
				site_id BIGINT NOT NULL,
				locale VARCHAR(16) NOT NULL DEFAULT '',
				name VARCHAR(120) NOT NULL,
				rule_kind VARCHAR(32) NOT NULL,
				severity VARCHAR(16) NOT NULL DEFAULT 'error',
				content_type VARCHAR(64) NOT NULL DEFAULT '*',
				path_prefix VARCHAR(255) DEFAULT NULL,
				trigger_phrases JSON NOT NULL,
				required_disclaimer_text TEXT DEFAULT NULL,
				disclaimer_match_phrases JSON NOT NULL,
				rationale VARCHAR(300) NOT NULL DEFAULT '',
				priority INTEGER NOT NULL DEFAULT 100,
				enabled BOOLEAN NOT NULL DEFAULT TRUE,
				created_at TIMESTAMP(0) WITH TIME ZONE NOT NULL,
				updated_at TIMESTAMP(0) WITH TIME ZONE NOT NULL
			)
			SQL, $regRules));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ch_reg_rules_site_enabled ON %s (site_id, enabled, priority, id)', $regRules));

		$this->addSql(sprintf(<<<'SQL'
			CREATE TABLE IF NOT EXISTS %s (
				id BIGSERIAL PRIMARY KEY,
				site_id BIGINT NOT NULL,
				object_type VARCHAR(64) NOT NULL,
				object_id BIGINT NOT NULL,
				content_locale VARCHAR(16) NOT NULL DEFAULT '',
				content_hash VARCHAR(64) NOT NULL,
				overridden_codes JSON NOT NULL,
				reason TEXT NOT NULL,
				granted_by_user_id BIGINT NOT NULL,
				expires_at TIMESTAMP(0) WITH TIME ZONE NOT NULL,
				created_at TIMESTAMP(0) WITH TIME ZONE NOT NULL
			)
			SQL, $overrides));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ch_overrides_lookup ON %s (site_id, object_type, object_id, content_hash, expires_at)', $overrides));
	}

	public function down(Schema $schema): void
	{
		$s = $this->resolveSchema();
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s.%s', $s, $this->connection->quoteSingleIdentifier('content_health_compliance_overrides')));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s.%s', $s, $this->connection->quoteSingleIdentifier('content_health_regulatory_rules')));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s.%s', $s, $this->connection->quoteSingleIdentifier('content_health_glossary_terms')));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s.%s', $s, $this->connection->quoteSingleIdentifier('content_health_style_guides')));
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
