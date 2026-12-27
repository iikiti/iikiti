<?php

declare(strict_types=1);

namespace iikiti\Extension\Directory\Migrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;

final class Version20261227000001 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Create iikiti-directory tables (directory_definitions, directory_submission_profiles, directory_submission_links, directory_owner_edit_tokens, directory_entry_index) with composite, GIN, and partial spatial indexes.';
	}

	public function up(Schema $schema): void
	{
		if (!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
			throw new \RuntimeException('iikiti-directory migration requires PostgreSQL.');
		}

		$s = new ObjectLookupViewBuilder()->resolveSchemaName($this->connection);
		$q = static fn (string $t): string => '' !== $s ? $s.'.'.$t : $t;

		$this->addSql(sprintf(
			"CREATE TABLE IF NOT EXISTS %s (
				id BIGSERIAL PRIMARY KEY,
				site_id BIGINT NOT NULL,
				slug VARCHAR(120) NOT NULL,
				title VARCHAR(200) NOT NULL,
				content_type_slug VARCHAR(64) NOT NULL,
				facets_config JSONB NOT NULL DEFAULT '{}'::jsonb,
				sort_config JSONB NOT NULL DEFAULT '{\"default\":\"newest\",\"options\":[]}'::jsonb,
				display_config JSONB NOT NULL DEFAULT '{\"pageSize\":20,\"columns\":[]}'::jsonb,
				map_config JSONB NOT NULL DEFAULT '{\"providerKey\":\"osm_leaflet\",\"defaultZoom\":10}'::jsonb,
				enabled BOOLEAN NOT NULL DEFAULT TRUE,
				created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
				updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
				CONSTRAINT uniq_directory_definitions_site_slug UNIQUE (site_id, slug)
			)",
			$q('directory_definitions'),
		));
		$this->addSql(sprintf(
			'CREATE INDEX IF NOT EXISTS idx_directory_definitions_site_ct ON %s (site_id, content_type_slug)',
			$q('directory_definitions'),
		));

		$this->addSql(sprintf(
			"CREATE TABLE IF NOT EXISTS %s (
				id BIGSERIAL PRIMARY KEY,
				site_id BIGINT NOT NULL,
				directory_id BIGINT NULL REFERENCES %s (id) ON DELETE SET NULL,
				slug VARCHAR(120) NOT NULL,
				title VARCHAR(200) NOT NULL,
				form_id BIGINT NOT NULL,
				content_type_slug VARCHAR(64) NOT NULL,
				title_field_path VARCHAR(160) NOT NULL DEFAULT 'title',
				field_map JSONB NOT NULL DEFAULT '{}'::jsonb,
				taxonomy_map JSONB NOT NULL DEFAULT '{}'::jsonb,
				media_map JSONB NOT NULL DEFAULT '{}'::jsonb,
				geo_map JSONB NOT NULL DEFAULT '{}'::jsonb,
				initial_workflow_transition VARCHAR(32) NOT NULL DEFAULT 'submit_for_review',
				edit_policy VARCHAR(24) NOT NULL DEFAULT 'remoderate',
				owner_edit_enabled BOOLEAN NOT NULL DEFAULT TRUE,
				owner_edit_ttl_seconds INTEGER NOT NULL DEFAULT 2592000,
				owner_edit_max_uses INTEGER NULL,
				submitter_email_field_path VARCHAR(160) NULL,
				anonymous_uploads_enabled BOOLEAN NOT NULL DEFAULT FALSE,
				upload_constraints JSONB NOT NULL DEFAULT '{}'::jsonb,
				confirmation_config JSONB NOT NULL DEFAULT '{}'::jsonb,
				enabled BOOLEAN NOT NULL DEFAULT TRUE,
				created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
				updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
				CONSTRAINT uniq_directory_profiles_site_slug UNIQUE (site_id, slug)
			)",
			$q('directory_submission_profiles'),
			$q('directory_definitions'),
		));
		$this->addSql(sprintf(
			'CREATE INDEX IF NOT EXISTS idx_directory_profiles_site_form ON %s (site_id, form_id)',
			$q('directory_submission_profiles'),
		));
		$this->addSql(sprintf(
			'CREATE INDEX IF NOT EXISTS idx_directory_profiles_directory ON %s (directory_id) WHERE directory_id IS NOT NULL',
			$q('directory_submission_profiles'),
		));

		$this->addSql(sprintf(
			'CREATE TABLE IF NOT EXISTS %s (
				id BIGSERIAL PRIMARY KEY,
				site_id BIGINT NOT NULL,
				profile_id BIGINT NOT NULL REFERENCES %s (id) ON DELETE CASCADE,
				form_submission_id BIGINT NULL,
				entry_id BIGINT NOT NULL,
				submitter_user_id BIGINT NULL,
				submitter_email_hash CHAR(64) NULL,
				submitter_email_key_id VARCHAR(64) NULL,
				submitter_email_encrypted TEXT NULL,
				pending_edit_payload JSONB NULL,
				pending_edit_submitted_at TIMESTAMPTZ NULL,
				created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
				updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
			)',
			$q('directory_submission_links'),
			$q('directory_submission_profiles'),
		));
		$this->addSql(sprintf(
			'CREATE INDEX IF NOT EXISTS idx_directory_links_site_entry ON %s (site_id, entry_id)',
			$q('directory_submission_links'),
		));
		$this->addSql(sprintf(
			'CREATE INDEX IF NOT EXISTS idx_directory_links_profile ON %s (profile_id)',
			$q('directory_submission_links'),
		));
		$this->addSql(sprintf(
			'CREATE INDEX IF NOT EXISTS idx_directory_links_pending ON %s (site_id, pending_edit_submitted_at) WHERE pending_edit_payload IS NOT NULL',
			$q('directory_submission_links'),
		));
		$this->addSql(sprintf(
			'CREATE INDEX IF NOT EXISTS idx_directory_links_email_hash ON %s (site_id, submitter_email_hash) WHERE submitter_email_hash IS NOT NULL',
			$q('directory_submission_links'),
		));

		$this->addSql(sprintf(
			'CREATE TABLE IF NOT EXISTS %s (
				id BIGSERIAL PRIMARY KEY,
				token_id CHAR(32) NOT NULL,
				site_id BIGINT NOT NULL,
				entry_id BIGINT NOT NULL,
				profile_id BIGINT NOT NULL REFERENCES %s (id) ON DELETE CASCADE,
				state_salt CHAR(32) NOT NULL,
				expires_at TIMESTAMPTZ NOT NULL,
				revoked_at TIMESTAMPTZ NULL,
				use_count INTEGER NOT NULL DEFAULT 0,
				max_uses INTEGER NULL,
				last_used_at TIMESTAMPTZ NULL,
				created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
				CONSTRAINT uniq_directory_owner_edit_token_id UNIQUE (token_id)
			)',
			$q('directory_owner_edit_tokens'),
			$q('directory_submission_profiles'),
		));
		$this->addSql(sprintf(
			'CREATE INDEX IF NOT EXISTS idx_directory_tokens_site_entry ON %s (site_id, entry_id)',
			$q('directory_owner_edit_tokens'),
		));
		$this->addSql(sprintf(
			'CREATE INDEX IF NOT EXISTS idx_directory_tokens_profile ON %s (profile_id)',
			$q('directory_owner_edit_tokens'),
		));

		$this->addSql(sprintf(
			"CREATE TABLE IF NOT EXISTS %s (
				entry_id BIGINT PRIMARY KEY,
				site_id BIGINT NOT NULL,
				content_type_slug VARCHAR(64) NOT NULL,
				title VARCHAR(255) NOT NULL,
				slug VARCHAR(128) NOT NULL,
				path VARCHAR(512) NULL,
				is_published BOOLEAN NOT NULL DEFAULT FALSE,
				publish_state VARCHAR(32) NOT NULL DEFAULT 'draft',
				latitude DOUBLE PRECISION NULL,
				longitude DOUBLE PRECISION NULL,
				facet_values JSONB NOT NULL DEFAULT '{}'::jsonb,
				sort_values JSONB NOT NULL DEFAULT '{}'::jsonb,
				term_ids BIGINT[] NULL,
				search_vector TSVECTOR NULL,
				updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
			)",
			$q('directory_entry_index'),
		));
		$this->addSql(sprintf(
			'CREATE INDEX IF NOT EXISTS idx_directory_entry_index_site_ct_pub ON %s (site_id, content_type_slug, is_published)',
			$q('directory_entry_index'),
		));
		$this->addSql(sprintf(
			'CREATE INDEX IF NOT EXISTS idx_directory_entry_index_geo ON %s (site_id, content_type_slug, latitude, longitude) WHERE is_published = TRUE AND latitude IS NOT NULL AND longitude IS NOT NULL',
			$q('directory_entry_index'),
		));
		$this->addSql(sprintf(
			'CREATE INDEX IF NOT EXISTS idx_directory_entry_index_facets_gin ON %s USING GIN (facet_values)',
			$q('directory_entry_index'),
		));
		$this->addSql(sprintf(
			'CREATE INDEX IF NOT EXISTS idx_directory_entry_index_terms_gin ON %s USING GIN (term_ids)',
			$q('directory_entry_index'),
		));
		$this->addSql(sprintf(
			'CREATE INDEX IF NOT EXISTS idx_directory_entry_index_fts_gin ON %s USING GIN (search_vector)',
			$q('directory_entry_index'),
		));
	}

	public function down(Schema $schema): void
	{
		$s = new ObjectLookupViewBuilder()->resolveSchemaName($this->connection);
		$q = static fn (string $t): string => '' !== $s ? $s.'.'.$t : $t;

		$this->addSql(sprintf('DROP TABLE IF EXISTS %s', $q('directory_entry_index')));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s', $q('directory_owner_edit_tokens')));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s', $q('directory_submission_links')));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s', $q('directory_submission_profiles')));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s', $q('directory_definitions')));
	}
}
