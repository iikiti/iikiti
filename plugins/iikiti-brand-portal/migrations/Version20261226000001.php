<?php

declare(strict_types=1);

namespace iikiti\Extension\BrandPortal\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261226000001 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Create iikiti-brand-portal standalone tables (brand_portals, brand_portal_share_links, brand_portal_download_requests, brand_portal_review_feedback).';
	}

	public function up(Schema $schema): void
	{
		$s = $this->resolveSchema();
		$portals = $s.'.'.$this->connection->quoteSingleIdentifier('brand_portals');
		$links = $s.'.'.$this->connection->quoteSingleIdentifier('brand_portal_share_links');
		$requests = $s.'.'.$this->connection->quoteSingleIdentifier('brand_portal_download_requests');
		$feedback = $s.'.'.$this->connection->quoteSingleIdentifier('brand_portal_review_feedback');

		$this->addSql(sprintf(<<<'SQL'
			CREATE TABLE IF NOT EXISTS %s (
				id BIGSERIAL PRIMARY KEY,
				site_id BIGINT NOT NULL,
				slug VARCHAR(120) NOT NULL,
				title VARCHAR(200) NOT NULL,
				description TEXT DEFAULT NULL,
				enabled BOOLEAN NOT NULL DEFAULT TRUE,
				access_mode VARCHAR(16) NOT NULL DEFAULT 'public',
				passcode_hash VARCHAR(255) DEFAULT NULL,
				sync_design_tokens BOOLEAN NOT NULL DEFAULT TRUE,
				manual_tokens_override JSON DEFAULT NULL,
				logo_assets JSON NOT NULL,
				featured_collection_ids JSON NOT NULL,
				guidelines_markdown TEXT DEFAULT NULL,
				preset_sizes JSON NOT NULL,
				require_download_approval BOOLEAN NOT NULL DEFAULT FALSE,
				watermark_previews BOOLEAN NOT NULL DEFAULT FALSE,
				watermark_config JSON NOT NULL,
				created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
				updated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
				CONSTRAINT uniq_brand_portals_site_slug UNIQUE (site_id, slug)
			)
			SQL, $portals));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_brand_portals_site_enabled ON %s (site_id, enabled)', $portals));

		$this->addSql(sprintf(<<<'SQL'
			CREATE TABLE IF NOT EXISTS %s (
				id BIGSERIAL PRIMARY KEY,
				site_id BIGINT NOT NULL,
				portal_id BIGINT DEFAULT NULL,
				collection_id BIGINT NOT NULL,
				label VARCHAR(200) NOT NULL,
				token_hash VARCHAR(64) NOT NULL,
				token_prefix VARCHAR(8) NOT NULL,
				passcode_hash VARCHAR(255) DEFAULT NULL,
				expires_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
				revoked_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
				max_views INTEGER DEFAULT NULL,
				view_count INTEGER NOT NULL DEFAULT 0,
				max_downloads INTEGER DEFAULT NULL,
				download_count INTEGER NOT NULL DEFAULT 0,
				watermark_enabled BOOLEAN NOT NULL DEFAULT FALSE,
				watermark_config JSON NOT NULL,
				allow_downloads BOOLEAN NOT NULL DEFAULT TRUE,
				require_download_approval BOOLEAN NOT NULL DEFAULT FALSE,
				allowed_preset_keys JSON NOT NULL,
				created_by_user_id BIGINT DEFAULT NULL,
				created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
				updated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
				CONSTRAINT uniq_bp_share_links_token_hash UNIQUE (token_hash)
			)
			SQL, $links));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_bp_share_links_site_state ON %s (site_id, revoked_at, expires_at)', $links));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_bp_share_links_collection ON %s (collection_id)', $links));

		$this->addSql(sprintf(<<<'SQL'
			CREATE TABLE IF NOT EXISTS %s (
				id BIGSERIAL PRIMARY KEY,
				site_id BIGINT NOT NULL,
				portal_id BIGINT DEFAULT NULL,
				share_link_id BIGINT DEFAULT NULL,
				asset_id BIGINT DEFAULT NULL,
				collection_id BIGINT DEFAULT NULL,
				preset_key VARCHAR(64) NOT NULL DEFAULT 'original',
				requester_name VARCHAR(160) NOT NULL,
				requester_email VARCHAR(255) NOT NULL,
				requester_company VARCHAR(160) DEFAULT NULL,
				usage_reason TEXT NOT NULL,
				status VARCHAR(24) NOT NULL DEFAULT 'pending',
				reviewed_by_user_id BIGINT DEFAULT NULL,
				reviewed_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
				review_notes TEXT DEFAULT NULL,
				grant_token_hash VARCHAR(64) DEFAULT NULL,
				grant_expires_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
				grant_max_downloads INTEGER NOT NULL DEFAULT 3,
				grant_download_count INTEGER NOT NULL DEFAULT 0,
				created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
				CONSTRAINT uniq_bp_dl_req_grant_hash UNIQUE (grant_token_hash)
			)
			SQL, $requests));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_bp_dl_req_site_status ON %s (site_id, status, created_at)', $requests));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_bp_dl_req_email ON %s (requester_email)', $requests));

		$this->addSql(sprintf(<<<'SQL'
			CREATE TABLE IF NOT EXISTS %s (
				id BIGSERIAL PRIMARY KEY,
				site_id BIGINT NOT NULL,
				share_link_id BIGINT NOT NULL,
				asset_id BIGINT NOT NULL,
				reviewer_name VARCHAR(160) NOT NULL,
				reviewer_email VARCHAR(255) NOT NULL,
				decision VARCHAR(24) NOT NULL DEFAULT 'comment',
				comment TEXT NOT NULL,
				created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL
			)
			SQL, $feedback));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_bp_feedback_share_asset ON %s (share_link_id, asset_id)', $feedback));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_bp_feedback_email ON %s (reviewer_email)', $feedback));
	}

	public function down(Schema $schema): void
	{
		$s = $this->resolveSchema();
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s.%s', $s, $this->connection->quoteSingleIdentifier('brand_portal_review_feedback')));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s.%s', $s, $this->connection->quoteSingleIdentifier('brand_portal_download_requests')));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s.%s', $s, $this->connection->quoteSingleIdentifier('brand_portal_share_links')));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s.%s', $s, $this->connection->quoteSingleIdentifier('brand_portals')));
	}

	private function resolveSchema(): string
	{
		$schemaName = $_ENV['DB_SCHEMA'] ?? $_SERVER['DB_SCHEMA'] ?? getenv('DB_SCHEMA');
		if (!is_string($schemaName) || '' === $schemaName || 1 !== preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $schemaName)) {
			throw new \RuntimeException('DB_SCHEMA must be configured as a simple PostgreSQL schema identifier.');
		}

		return $schemaName;
	}
}
