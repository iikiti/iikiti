<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceTaxProviders\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;

final class Version20261220111000 extends AbstractMigration
{
	#[\Override]
	public function getDescription(): string
	{
		return 'Create standalone operational tables for live tax provider configs, tax transaction lifecycle records, and EU/UK VAT validation cache.';
	}

	#[\Override]
	public function up(Schema $schema): void
	{
		$qSchema = $this->connection->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($this->connection));

		$this->addSql(sprintf(
			<<<'SQL'
				CREATE TABLE IF NOT EXISTS %1$s.ecommerce_tax_provider_configs (
					id BIGSERIAL PRIMARY KEY,
					site_id BIGINT NOT NULL,
					provider_code VARCHAR(64) NOT NULL DEFAULT 'none',
					environment VARCHAR(16) NOT NULL DEFAULT 'sandbox',
					enabled BOOLEAN NOT NULL DEFAULT FALSE,
					fallback_policy VARCHAR(32) NOT NULL DEFAULT 'fail_closed',
					commit_transactions BOOLEAN NOT NULL DEFAULT TRUE,
					vat_validation_enabled BOOLEAN NOT NULL DEFAULT FALSE,
					vat_reverse_charge_enabled BOOLEAN NOT NULL DEFAULT FALSE,
					seller_country_code VARCHAR(2) DEFAULT NULL,
					origin_address_json JSONB DEFAULT NULL,
					provider_options_json JSONB NOT NULL DEFAULT '{}'::jsonb,
					updated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
					CONSTRAINT uniq_ecom_tax_prov_cfg_site UNIQUE (site_id)
				)
				SQL,
			$qSchema,
		));

		$this->addSql(sprintf(
			<<<'SQL'
				CREATE TABLE IF NOT EXISTS %1$s.ecommerce_tax_transactions (
					id BIGSERIAL PRIMARY KEY,
					site_id BIGINT NOT NULL,
					order_id BIGINT NOT NULL,
					order_number VARCHAR(64) NOT NULL,
					provider_code VARCHAR(64) NOT NULL,
					external_calculation_id VARCHAR(191) DEFAULT NULL,
					external_transaction_id VARCHAR(191) DEFAULT NULL,
					state VARCHAR(32) NOT NULL DEFAULT 'quoted',
					total_tax_minor BIGINT NOT NULL DEFAULT 0,
					currency_code VARCHAR(3) NOT NULL DEFAULT 'USD',
					vat_reverse_charge BOOLEAN NOT NULL DEFAULT FALSE,
					customer_vat_id VARCHAR(32) DEFAULT NULL,
					last_error VARCHAR(255) DEFAULT NULL,
					created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
					updated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
					CONSTRAINT uniq_ecom_tax_tx_site_order_prov UNIQUE (site_id, order_id, provider_code)
				)
				SQL,
			$qSchema,
		));
		$this->addSql(sprintf(
			'CREATE INDEX IF NOT EXISTS idx_ecom_tax_tx_site_state ON %s.ecommerce_tax_transactions (site_id, state, created_at)',
			$qSchema,
		));

		$this->addSql(sprintf(
			<<<'SQL'
				CREATE TABLE IF NOT EXISTS %1$s.ecommerce_vat_validations (
					id BIGSERIAL PRIMARY KEY,
					site_id BIGINT NOT NULL,
					country_code VARCHAR(2) NOT NULL,
					vat_number VARCHAR(32) NOT NULL,
					valid BOOLEAN NOT NULL DEFAULT FALSE,
					trader_name VARCHAR(191) DEFAULT NULL,
					trader_address TEXT DEFAULT NULL,
					source VARCHAR(32) NOT NULL,
					request_identifier VARCHAR(64) DEFAULT NULL,
					validated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
					expires_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
					CONSTRAINT uniq_ecom_vat_val_site_cc_num UNIQUE (site_id, country_code, vat_number)
				)
				SQL,
			$qSchema,
		));
	}

	#[\Override]
	public function down(Schema $schema): void
	{
		$qSchema = $this->connection->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($this->connection));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s.ecommerce_vat_validations', $qSchema));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s.ecommerce_tax_transactions', $qSchema));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s.ecommerce_tax_provider_configs', $qSchema));
	}
}
