<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentHealth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261226000001 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Create Content Health consent & third-party script drift scanner tables.';
	}

	public function up(Schema $schema): void
	{
		$s = $this->resolveSchema();
		$scans = $s.'.'.$this->connection->quoteSingleIdentifier('content_health_consent_drift_scans');
		$issues = $s.'.'.$this->connection->quoteSingleIdentifier('content_health_consent_drift_issues');
		$allowlist = $s.'.'.$this->connection->quoteSingleIdentifier('content_health_consent_allowlist');

		$this->addSql(sprintf(<<<'SQL'
			CREATE TABLE IF NOT EXISTS %s (
				id BIGSERIAL PRIMARY KEY,
				site_id BIGINT NOT NULL,
				status VARCHAR(24) NOT NULL,
				trigger_type VARCHAR(24) NOT NULL,
				pages_scanned INTEGER NOT NULL DEFAULT 0,
				csp_reports_correlated INTEGER NOT NULL DEFAULT 0,
				headless_used BOOLEAN NOT NULL DEFAULT FALSE,
				findings_opened INTEGER NOT NULL DEFAULT 0,
				findings_resolved INTEGER NOT NULL DEFAULT 0,
				error_message TEXT DEFAULT NULL,
				started_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
				completed_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
				created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL
			)
			SQL, $scans));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ch_drift_scans_site_created ON %s (site_id, created_at)', $scans));

		$this->addSql(sprintf(<<<'SQL'
			CREATE TABLE IF NOT EXISTS %s (
				id BIGSERIAL PRIMARY KEY,
				site_id BIGINT NOT NULL,
				fingerprint VARCHAR(64) NOT NULL,
				finding_type VARCHAR(48) NOT NULL,
				severity VARCHAR(16) NOT NULL,
				identifier VARCHAR(512) NOT NULL,
				origin VARCHAR(255) DEFAULT NULL,
				source_signals JSON NOT NULL,
				affected_paths JSON NOT NULL,
				csp_violation_count INTEGER NOT NULL DEFAULT 0,
				matched_known_vendor VARCHAR(120) DEFAULT NULL,
				remediation_hint TEXT NOT NULL,
				status VARCHAR(24) NOT NULL,
				missed_scans INTEGER NOT NULL DEFAULT 0,
				workflow_instance_id BIGINT DEFAULT NULL,
				first_detected_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
				last_detected_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
				resolved_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
				resolution_note TEXT DEFAULT NULL,
				resolved_by_user_id BIGINT DEFAULT NULL,
				CONSTRAINT uniq_ch_drift_issues_site_fp UNIQUE (site_id, fingerprint)
			)
			SQL, $issues));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ch_drift_issues_site_status_sev ON %s (site_id, status, severity)', $issues));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ch_drift_issues_site_last_seen ON %s (site_id, last_detected_at)', $issues));

		$this->addSql(sprintf(<<<'SQL'
			CREATE TABLE IF NOT EXISTS %s (
				id BIGSERIAL PRIMARY KEY,
				site_id BIGINT NOT NULL,
				entry_type VARCHAR(24) NOT NULL,
				pattern VARCHAR(255) NOT NULL,
				reason TEXT NOT NULL,
				expires_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
				created_by_user_id BIGINT DEFAULT NULL,
				created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL
			)
			SQL, $allowlist));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ch_consent_allowlist_site_type ON %s (site_id, entry_type)', $allowlist));
	}

	public function down(Schema $schema): void
	{
		$s = $this->resolveSchema();
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s.%s', $s, $this->connection->quoteSingleIdentifier('content_health_consent_allowlist')));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s.%s', $s, $this->connection->quoteSingleIdentifier('content_health_consent_drift_issues')));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s.%s', $s, $this->connection->quoteSingleIdentifier('content_health_consent_drift_scans')));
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
