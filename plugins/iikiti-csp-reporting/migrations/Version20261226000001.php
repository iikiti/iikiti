<?php

declare(strict_types=1);

namespace iikiti\Extension\CspReporting\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261226000001 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Add normalized origin, document path, format, fingerprint columns and composite indexes to csp_reports.';
	}

	public function up(Schema $schema): void
	{
		$schemaName = $this->resolveSchema();
		$table = $schemaName.'.'.$this->connection->quoteSingleIdentifier('csp_reports');

		$this->addSql(sprintf('ALTER TABLE %s ADD COLUMN IF NOT EXISTS blocked_origin VARCHAR(255) DEFAULT NULL', $table));
		$this->addSql(sprintf('ALTER TABLE %s ADD COLUMN IF NOT EXISTS document_path VARCHAR(512) DEFAULT NULL', $table));
		$this->addSql(sprintf('ALTER TABLE %s ADD COLUMN IF NOT EXISTS report_format VARCHAR(32) DEFAULT NULL', $table));
		$this->addSql(sprintf('ALTER TABLE %s ADD COLUMN IF NOT EXISTS fingerprint VARCHAR(64) DEFAULT NULL', $table));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_csp_reports_site_created ON %s (site_id, created_at)', $table));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_csp_reports_site_fingerprint ON %s (site_id, fingerprint)', $table));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_csp_reports_site_origin ON %s (site_id, blocked_origin)', $table));
	}

	public function down(Schema $schema): void
	{
		$schemaName = $this->resolveSchema();
		$table = $schemaName.'.'.$this->connection->quoteSingleIdentifier('csp_reports');

		$this->addSql(sprintf('DROP INDEX IF EXISTS %s.idx_csp_reports_site_origin', $schemaName));
		$this->addSql(sprintf('DROP INDEX IF EXISTS %s.idx_csp_reports_site_fingerprint', $schemaName));
		$this->addSql(sprintf('DROP INDEX IF EXISTS %s.idx_csp_reports_site_created', $schemaName));
		$this->addSql(sprintf('ALTER TABLE %s DROP COLUMN IF EXISTS fingerprint', $table));
		$this->addSql(sprintf('ALTER TABLE %s DROP COLUMN IF EXISTS report_format', $table));
		$this->addSql(sprintf('ALTER TABLE %s DROP COLUMN IF EXISTS document_path', $table));
		$this->addSql(sprintf('ALTER TABLE %s DROP COLUMN IF EXISTS blocked_origin', $table));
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
