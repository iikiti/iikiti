<?php

declare(strict_types=1);

namespace iikiti\Extension\ConsentManagement\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261205170000 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Create Consent Management v2 tables (groups, services, records, receipts, sync tokens, leak scans & findings).';
	}

	public function up(Schema $schema): void
	{
		$this->addSql('CREATE TABLE IF NOT EXISTS consent_groups (
			id BIGSERIAL PRIMARY KEY,
			slug VARCHAR(64) NOT NULL,
			name VARCHAR(160) NOT NULL,
			cookie_domain VARCHAR(255) DEFAULT NULL,
			policy_version INT NOT NULL DEFAULT 1,
			config_json JSON NOT NULL,
			created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
			updated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL
		)');
		$this->addSql('CREATE UNIQUE INDEX IF NOT EXISTS uniq_consent_groups_slug ON consent_groups (slug)');

		$this->addSql('CREATE TABLE IF NOT EXISTS consent_group_sites (
			id BIGSERIAL PRIMARY KEY,
			consent_group_id BIGINT NOT NULL,
			site_id BIGINT NOT NULL,
			created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL
		)');
		$this->addSql('CREATE UNIQUE INDEX IF NOT EXISTS uniq_consent_group_sites_site_id ON consent_group_sites (site_id)');
		$this->addSql('CREATE INDEX IF NOT EXISTS idx_consent_group_sites_group_id ON consent_group_sites (consent_group_id)');

		$this->addSql('CREATE TABLE IF NOT EXISTS consent_services (
			id BIGSERIAL PRIMARY KEY,
			consent_group_id BIGINT DEFAULT NULL,
			service_key VARCHAR(64) NOT NULL,
			name VARCHAR(160) NOT NULL,
			category VARCHAR(32) NOT NULL,
			iab_vendor_id INT DEFAULT NULL,
			iab_purpose_ids JSON NOT NULL,
			domains JSON NOT NULL,
			script_patterns JSON NOT NULL,
			embed_patterns JSON NOT NULL,
			cookies JSON NOT NULL,
			storage_keys JSON NOT NULL,
			privacy_policy_url VARCHAR(512) DEFAULT NULL,
			blocking_mode VARCHAR(16) NOT NULL DEFAULT \'all\',
			enabled BOOLEAN NOT NULL DEFAULT TRUE,
			source VARCHAR(16) NOT NULL DEFAULT \'custom\'
		)');
		$this->addSql('CREATE UNIQUE INDEX IF NOT EXISTS uniq_consent_services_group_key ON consent_services (consent_group_id, service_key)');
		$this->addSql('CREATE INDEX IF NOT EXISTS idx_consent_services_category ON consent_services (category)');

		$this->addSql('CREATE TABLE IF NOT EXISTS consent_records (
			id BIGSERIAL PRIMARY KEY,
			consent_group_id BIGINT NOT NULL,
			site_id BIGINT NOT NULL,
			user_id BIGINT DEFAULT NULL,
			subject_id VARCHAR(128) DEFAULT NULL,
			policy_version INT NOT NULL DEFAULT 1,
			categories_json JSON NOT NULL,
			services_json JSON NOT NULL,
			vendors_json JSON NOT NULL,
			legal_framework VARCHAR(32) NOT NULL DEFAULT \'default\',
			geo_country VARCHAR(8) DEFAULT NULL,
			geo_region VARCHAR(16) DEFAULT NULL,
			signals_json JSON NOT NULL,
			gpp_string TEXT DEFAULT NULL,
			tc_string TEXT DEFAULT NULL,
			usp_string VARCHAR(16) DEFAULT NULL,
			latest_proof_token VARCHAR(64) NOT NULL,
			consented_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
			expires_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
			updated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL
		)');
		$this->addSql('CREATE INDEX IF NOT EXISTS idx_consent_records_group_user ON consent_records (consent_group_id, user_id)');
		$this->addSql('CREATE INDEX IF NOT EXISTS idx_consent_records_group_subject ON consent_records (consent_group_id, subject_id)');
		$this->addSql('CREATE INDEX IF NOT EXISTS idx_consent_records_site_id ON consent_records (site_id)');
		$this->addSql('CREATE INDEX IF NOT EXISTS idx_consent_records_expires_at ON consent_records (expires_at)');
		$this->addSql('CREATE UNIQUE INDEX IF NOT EXISTS uniq_consent_records_group_user ON consent_records (consent_group_id, user_id) WHERE user_id IS NOT NULL');
		$this->addSql('CREATE UNIQUE INDEX IF NOT EXISTS uniq_consent_records_group_subject ON consent_records (consent_group_id, subject_id) WHERE subject_id IS NOT NULL AND user_id IS NULL');

		$this->addSql('CREATE TABLE IF NOT EXISTS consent_receipts (
			id BIGSERIAL PRIMARY KEY,
			consent_record_id BIGINT DEFAULT NULL,
			consent_group_id BIGINT NOT NULL,
			site_id BIGINT NOT NULL,
			user_id BIGINT DEFAULT NULL,
			subject_id VARCHAR(128) DEFAULT NULL,
			event_type VARCHAR(24) NOT NULL,
			proof_token VARCHAR(64) NOT NULL,
			policy_version INT NOT NULL DEFAULT 1,
			categories_json JSON NOT NULL,
			services_json JSON NOT NULL,
			vendors_json JSON NOT NULL,
			legal_framework VARCHAR(32) NOT NULL DEFAULT \'default\',
			geo_country VARCHAR(8) DEFAULT NULL,
			geo_region VARCHAR(16) DEFAULT NULL,
			signals_json JSON NOT NULL,
			gpp_string TEXT DEFAULT NULL,
			tc_string TEXT DEFAULT NULL,
			usp_string VARCHAR(16) DEFAULT NULL,
			banner_copy_hash VARCHAR(64) DEFAULT NULL,
			ip_address VARCHAR(128) DEFAULT NULL,
			user_agent TEXT DEFAULT NULL,
			created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL
		)');
		$this->addSql('CREATE UNIQUE INDEX IF NOT EXISTS uniq_consent_receipts_proof_token ON consent_receipts (proof_token)');
		$this->addSql('CREATE INDEX IF NOT EXISTS idx_consent_receipts_group_created ON consent_receipts (consent_group_id, created_at)');
		$this->addSql('CREATE INDEX IF NOT EXISTS idx_consent_receipts_site_created ON consent_receipts (site_id, created_at)');
		$this->addSql('CREATE INDEX IF NOT EXISTS idx_consent_receipts_user_id ON consent_receipts (user_id)');
		$this->addSql('CREATE INDEX IF NOT EXISTS idx_consent_receipts_subject_id ON consent_receipts (subject_id)');

		$this->addSql('CREATE TABLE IF NOT EXISTS consent_sync_tokens (
			id BIGSERIAL PRIMARY KEY,
			token_hash VARCHAR(64) NOT NULL,
			consent_group_id BIGINT NOT NULL,
			subject_id VARCHAR(128) NOT NULL,
			source_site_id BIGINT NOT NULL,
			target_site_id BIGINT NOT NULL,
			expires_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
			consumed_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL
		)');
		$this->addSql('CREATE UNIQUE INDEX IF NOT EXISTS uniq_consent_sync_tokens_hash ON consent_sync_tokens (token_hash)');
		$this->addSql('CREATE INDEX IF NOT EXISTS idx_consent_sync_tokens_expires_at ON consent_sync_tokens (expires_at)');

		$this->addSql('CREATE TABLE IF NOT EXISTS consent_leak_scans (
			id BIGSERIAL PRIMARY KEY,
			site_id BIGINT NOT NULL,
			mode VARCHAR(24) NOT NULL,
			status VARCHAR(24) NOT NULL DEFAULT \'running\',
			urls_scanned INT NOT NULL DEFAULT 0,
			simulated_profiles JSON NOT NULL,
			summary_counts JSON NOT NULL,
			started_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
			completed_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL
		)');
		$this->addSql('CREATE INDEX IF NOT EXISTS idx_consent_leak_scans_site_started ON consent_leak_scans (site_id, started_at)');

		$this->addSql('CREATE TABLE IF NOT EXISTS consent_leak_findings (
			id BIGSERIAL PRIMARY KEY,
			scan_id BIGINT DEFAULT NULL,
			site_id BIGINT NOT NULL,
			url VARCHAR(512) NOT NULL,
			profile VARCHAR(32) NOT NULL,
			layer VARCHAR(32) NOT NULL,
			severity VARCHAR(16) NOT NULL,
			resource_type VARCHAR(32) NOT NULL,
			identifier VARCHAR(512) NOT NULL,
			offending_plugin VARCHAR(64) DEFAULT NULL,
			message TEXT NOT NULL,
			remediation TEXT NOT NULL,
			fingerprint VARCHAR(64) NOT NULL,
			status VARCHAR(16) NOT NULL DEFAULT \'open\',
			first_seen_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
			last_seen_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
			occurrences INT NOT NULL DEFAULT 1
		)');
		$this->addSql('CREATE INDEX IF NOT EXISTS idx_consent_leak_findings_scan_id ON consent_leak_findings (scan_id)');
		$this->addSql('CREATE INDEX IF NOT EXISTS idx_consent_leak_findings_site_fp ON consent_leak_findings (site_id, fingerprint)');
		$this->addSql('CREATE INDEX IF NOT EXISTS idx_consent_leak_findings_severity ON consent_leak_findings (severity)');
	}

	public function down(Schema $schema): void
	{
		$this->addSql('DROP TABLE IF EXISTS consent_leak_findings');
		$this->addSql('DROP TABLE IF EXISTS consent_leak_scans');
		$this->addSql('DROP TABLE IF EXISTS consent_sync_tokens');
		$this->addSql('DROP TABLE IF EXISTS consent_receipts');
		$this->addSql('DROP TABLE IF EXISTS consent_records');
		$this->addSql('DROP TABLE IF EXISTS consent_services');
		$this->addSql('DROP TABLE IF EXISTS consent_group_sites');
		$this->addSql('DROP TABLE IF EXISTS consent_groups');
	}
}
