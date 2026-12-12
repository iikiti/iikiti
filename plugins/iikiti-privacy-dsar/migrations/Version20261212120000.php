<?php

declare(strict_types=1);

namespace iikiti\Extension\PrivacyDsar\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261212120000 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Create dsar_requests, dsar_request_items, dsar_retention_policies, and dsar_retention_runs tables for iikiti-privacy-dsar.';
	}

	public function up(Schema $schema): void
	{
		$requests = $this->table('dsar_requests');
		$items = $this->table('dsar_request_items');
		$policies = $this->table('dsar_retention_policies');
		$runs = $this->table('dsar_retention_runs');

		$this->addSql(sprintf(
			"CREATE TABLE IF NOT EXISTS %s (
				id BIGSERIAL PRIMARY KEY,
				site_id BIGINT NOT NULL DEFAULT 0,
				request_uuid VARCHAR(36) NOT NULL,
				request_type VARCHAR(24) NOT NULL,
				intake_channel VARCHAR(24) NOT NULL,
				status VARCHAR(32) NOT NULL,
				subject_user_id BIGINT DEFAULT NULL,
				subject_email_hash VARCHAR(64) DEFAULT NULL,
				subject_email_hash_key_id VARCHAR(64) DEFAULT NULL,
				subject_email_encrypted TEXT DEFAULT NULL,
				subject_email_key_id VARCHAR(64) DEFAULT NULL,
				subject_id VARCHAR(128) DEFAULT NULL,
				erasure_strategy VARCHAR(24) NOT NULL DEFAULT 'anonymize',
				legal_hold_override BOOLEAN NOT NULL DEFAULT FALSE,
				requester_note TEXT DEFAULT NULL,
				verification_token_hash VARCHAR(64) DEFAULT NULL,
				verification_expires_at TIMESTAMPTZ DEFAULT NULL,
				verified_at TIMESTAMPTZ DEFAULT NULL,
				due_at TIMESTAMPTZ NOT NULL,
				approved_by_user_id BIGINT DEFAULT NULL,
				approved_at TIMESTAMPTZ DEFAULT NULL,
				completed_at TIMESTAMPTZ DEFAULT NULL,
				export_artifact_path VARCHAR(255) DEFAULT NULL,
				export_sha256 VARCHAR(64) DEFAULT NULL,
				export_size_bytes BIGINT DEFAULT NULL,
				export_expires_at TIMESTAMPTZ DEFAULT NULL,
				export_download_token_hash VARCHAR(64) DEFAULT NULL,
				export_download_count INT NOT NULL DEFAULT 0,
				proof_hash VARCHAR(64) DEFAULT NULL,
				proof_json JSONB DEFAULT NULL,
				created_by_user_id BIGINT DEFAULT NULL,
				created_at TIMESTAMPTZ NOT NULL,
				updated_at TIMESTAMPTZ NOT NULL,
				CONSTRAINT uniq_dsar_request_uuid UNIQUE (request_uuid),
				CONSTRAINT uniq_dsar_verification_token_hash UNIQUE (verification_token_hash),
				CONSTRAINT uniq_dsar_download_token_hash UNIQUE (export_download_token_hash)
			)",
			$requests,
		));

		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_dsar_requests_site_status_due ON %s (site_id, status, due_at)', $requests));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_dsar_requests_email_hash ON %s (subject_email_hash)', $requests));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_dsar_requests_user ON %s (subject_user_id)', $requests));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_dsar_requests_export_expires ON %s (export_expires_at) WHERE export_artifact_path IS NOT NULL', $requests));

		$this->addSql(sprintf(
			"CREATE TABLE IF NOT EXISTS %s (
				id BIGSERIAL PRIMARY KEY,
				request_id BIGINT NOT NULL REFERENCES %s (id) ON DELETE CASCADE,
				contributor_key VARCHAR(120) NOT NULL,
				plugin_slug VARCHAR(80) NOT NULL,
				status VARCHAR(24) NOT NULL,
				outcome VARCHAR(32) DEFAULT NULL,
				record_count INT NOT NULL DEFAULT 0,
				affected_count INT NOT NULL DEFAULT 0,
				retained_count INT NOT NULL DEFAULT 0,
				legal_hold_reason TEXT DEFAULT NULL,
				blocking_reason TEXT DEFAULT NULL,
				error_message TEXT DEFAULT NULL,
				details_json JSONB NOT NULL DEFAULT '{}'::jsonb,
				started_at TIMESTAMPTZ DEFAULT NULL,
				finished_at TIMESTAMPTZ DEFAULT NULL,
				CONSTRAINT uniq_dsar_request_item_key UNIQUE (request_id, contributor_key)
			)",
			$items,
			$requests,
		));

		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_dsar_items_request ON %s (request_id)', $items));

		$this->addSql(sprintf(
			"CREATE TABLE IF NOT EXISTS %s (
				id BIGSERIAL PRIMARY KEY,
				site_id BIGINT NOT NULL DEFAULT 0,
				contributor_key VARCHAR(120) NOT NULL,
				category_key VARCHAR(80) NOT NULL,
				enabled BOOLEAN NOT NULL DEFAULT FALSE,
				retention_days INT NOT NULL,
				action VARCHAR(24) NOT NULL DEFAULT 'delete',
				legal_basis VARCHAR(64) NOT NULL DEFAULT 'legal_obligation',
				updated_by_user_id BIGINT DEFAULT NULL,
				updated_at TIMESTAMPTZ NOT NULL,
				CONSTRAINT uniq_dsar_retention_policy_key UNIQUE (site_id, contributor_key, category_key)
			)",
			$policies,
		));

		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_dsar_policies_site_enabled ON %s (site_id, enabled)', $policies));

		$this->addSql(sprintf(
			"CREATE TABLE IF NOT EXISTS %s (
				id BIGSERIAL PRIMARY KEY,
				site_id BIGINT NOT NULL DEFAULT 0,
				trigger_type VARCHAR(24) NOT NULL,
				dry_run BOOLEAN NOT NULL DEFAULT FALSE,
				status VARCHAR(24) NOT NULL,
				policies_evaluated INT NOT NULL DEFAULT 0,
				total_deleted INT NOT NULL DEFAULT 0,
				total_anonymized INT NOT NULL DEFAULT 0,
				summary_json JSONB NOT NULL DEFAULT '[]'::jsonb,
				started_at TIMESTAMPTZ NOT NULL,
				finished_at TIMESTAMPTZ DEFAULT NULL
			)",
			$runs,
		));

		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_dsar_runs_site_started ON %s (site_id, started_at DESC)', $runs));
	}

	public function down(Schema $schema): void
	{
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s', $this->table('dsar_retention_runs')));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s', $this->table('dsar_retention_policies')));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s', $this->table('dsar_request_items')));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s', $this->table('dsar_requests')));
	}

	private function table(string $name): string
	{
		$schema = $_ENV['DB_SCHEMA'] ?? $_SERVER['DB_SCHEMA'] ?? getenv('DB_SCHEMA');
		if (\is_string($schema) && '' !== trim($schema) && 1 === preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', trim($schema))) {
			return sprintf('"%s"."%s"', trim($schema), $name);
		}

		return sprintf('"%s"', $name);
	}
}
