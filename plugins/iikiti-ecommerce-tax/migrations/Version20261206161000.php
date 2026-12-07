<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceTax\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;

final class Version20261206161000 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Create iikiti-ecommerce-tax tables (tax classes, jurisdiction rates, source configs, exemptions).';
	}

	public function up(Schema $schema): void
	{
		$qSchema = $this->connection->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($this->connection));

		$this->addSql(sprintf(<<<'SQL'
				CREATE TABLE IF NOT EXISTS %1$s.ecommerce_tax_classes (
					id BIGSERIAL PRIMARY KEY,
					site_id BIGINT NOT NULL,
					code VARCHAR(64) NOT NULL,
					name VARCHAR(191) NOT NULL,
					is_default BOOLEAN NOT NULL DEFAULT FALSE,
					created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
					updated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
					CONSTRAINT uniq_ecom_tax_class_site_code UNIQUE (site_id, code)
				)
			SQL, $qSchema));

		$this->addSql(sprintf(<<<'SQL'
				CREATE TABLE IF NOT EXISTS %1$s.ecommerce_tax_jurisdiction_rates (
					id BIGSERIAL PRIMARY KEY,
					site_id BIGINT NOT NULL,
					source_code VARCHAR(64) NOT NULL DEFAULT 'manual',
					tax_class_code VARCHAR(64) NOT NULL DEFAULT 'standard',
					level VARCHAR(16) NOT NULL,
					country_code VARCHAR(2) NOT NULL,
					region_code VARCHAR(32) DEFAULT NULL,
					postal_prefix VARCHAR(32) DEFAULT NULL,
					rate_ppm INTEGER NOT NULL,
					is_compound BOOLEAN NOT NULL DEFAULT FALSE,
					priority INTEGER NOT NULL DEFAULT 0,
					effective_from TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
					effective_to TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
					label VARCHAR(191) NOT NULL,
					CONSTRAINT chk_ecom_tax_rate_ppm CHECK (rate_ppm >= 0 AND rate_ppm <= 1000000),
					CONSTRAINT chk_ecom_tax_level CHECK (level IN ('national', 'regional', 'local'))
				)
			SQL, $qSchema));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_tax_rate_lookup ON %s.ecommerce_tax_jurisdiction_rates (site_id, country_code, region_code, postal_prefix, tax_class_code)', $qSchema));

		$this->addSql(sprintf(<<<'SQL'
				CREATE TABLE IF NOT EXISTS %1$s.ecommerce_tax_source_configs (
					id BIGSERIAL PRIMARY KEY,
					site_id BIGINT NOT NULL,
					source_code VARCHAR(64) NOT NULL,
					enabled BOOLEAN NOT NULL DEFAULT TRUE,
					endpoint_url VARCHAR(512) DEFAULT NULL,
					check_interval_hours INTEGER NOT NULL DEFAULT 24,
					etag VARCHAR(255) DEFAULT NULL,
					last_modified_header VARCHAR(128) DEFAULT NULL,
					dataset_version VARCHAR(64) DEFAULT NULL,
					last_checked_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
					last_synced_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
					last_status VARCHAR(32) DEFAULT NULL,
					last_error TEXT DEFAULT NULL,
					CONSTRAINT uniq_ecom_tax_source_site_code UNIQUE (site_id, source_code)
				)
			SQL, $qSchema));

		$this->addSql(sprintf(<<<'SQL'
				CREATE TABLE IF NOT EXISTS %1$s.ecommerce_tax_exemptions (
					id BIGSERIAL PRIMARY KEY,
					site_id BIGINT NOT NULL,
					user_id BIGINT DEFAULT NULL REFERENCES %1$s.object_identity(id) ON DELETE CASCADE,
					user_group_id BIGINT DEFAULT NULL REFERENCES %1$s.object_identity(id) ON DELETE CASCADE,
					country_code VARCHAR(2) DEFAULT NULL,
					region_code VARCHAR(32) DEFAULT NULL,
					certificate_ref VARCHAR(191) DEFAULT NULL,
					verified_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
					expires_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL
				)
			SQL, $qSchema));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_tax_exemption_site ON %s.ecommerce_tax_exemptions (site_id, user_id, user_group_id)', $qSchema));
	}

	public function down(Schema $schema): void
	{
		$qSchema = $this->connection->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($this->connection));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s.ecommerce_tax_exemptions', $qSchema));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s.ecommerce_tax_source_configs', $qSchema));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s.ecommerce_tax_jurisdiction_rates', $qSchema));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s.ecommerce_tax_classes', $qSchema));
	}
}
