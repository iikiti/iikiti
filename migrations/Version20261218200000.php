<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261218200000 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Create static_export_builds table for static site export and JAMstack deploy hook tracking.';
	}

	public function up(Schema $schema): void
	{
		$this->addSql(<<<'SQL'
				CREATE TABLE static_export_builds (
					id BIGSERIAL NOT NULL,
					site_id BIGINT NOT NULL,
					target_id BIGINT NOT NULL,
					status VARCHAR(24) NOT NULL DEFAULT 'queued',
					trigger_source VARCHAR(24) NOT NULL DEFAULT 'manual',
					triggered_by_user_id BIGINT DEFAULT NULL,
					affected_paths JSON NOT NULL DEFAULT '[]',
					page_count INT NOT NULL DEFAULT 0,
					asset_count INT NOT NULL DEFAULT 0,
					artifact_path VARCHAR(512) DEFAULT NULL,
					manifest_sha256 VARCHAR(64) DEFAULT NULL,
					error_summary TEXT DEFAULT NULL,
					debounce_until TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL,
					started_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL,
					finished_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL,
					created_at TIMESTAMP(0) WITH TIME ZONE NOT NULL,
					PRIMARY KEY (id)
				)
			SQL);
		$this->addSql('CREATE INDEX idx_static_export_builds_site_created ON static_export_builds (site_id, created_at)');
		$this->addSql('CREATE INDEX idx_static_export_builds_target_status ON static_export_builds (target_id, status)');
	}

	public function down(Schema $schema): void
	{
		$this->addSql('DROP TABLE IF EXISTS static_export_builds');
	}
}
