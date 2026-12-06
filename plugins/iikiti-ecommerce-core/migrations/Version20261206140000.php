<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCore\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261206140000 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Create iikiti-ecommerce-core tables (store settings, currencies, exchange rates) and seed e-commerce RBAC roles.';
	}

	public function up(Schema $schema): void
	{
		$this->addSql(<<<'SQL'
				CREATE TABLE IF NOT EXISTS ecommerce_store_settings (
					id BIGSERIAL PRIMARY KEY,
					site_id BIGINT NOT NULL,
					base_currency VARCHAR(3) NOT NULL DEFAULT 'USD',
					tax_inclusive BOOLEAN NOT NULL DEFAULT FALSE,
					reservation_policy VARCHAR(32) NOT NULL DEFAULT 'checkout',
					reservation_ttl_seconds INTEGER NOT NULL DEFAULT 900,
					guest_cart_ttl_days INTEGER NOT NULL DEFAULT 14,
					order_number_prefix VARCHAR(16) NOT NULL DEFAULT 'ORD-',
					invoice_number_prefix VARCHAR(16) NOT NULL DEFAULT 'INV-',
					next_order_sequence BIGINT NOT NULL DEFAULT 1000,
					next_invoice_sequence BIGINT NOT NULL DEFAULT 1000,
					updated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
					CONSTRAINT uniq_ecom_store_settings_site UNIQUE (site_id)
				)
			SQL);

		$this->addSql(<<<'SQL'
				CREATE TABLE IF NOT EXISTS ecommerce_currencies (
					id BIGSERIAL PRIMARY KEY,
					site_id BIGINT NOT NULL,
					code VARCHAR(3) NOT NULL,
					enabled BOOLEAN NOT NULL DEFAULT TRUE,
					is_default BOOLEAN NOT NULL DEFAULT FALSE,
					created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
					CONSTRAINT uniq_ecom_currency_site_code UNIQUE (site_id, code)
				)
			SQL);

		$this->addSql(<<<'SQL'
				CREATE TABLE IF NOT EXISTS ecommerce_exchange_rates (
					id BIGSERIAL PRIMARY KEY,
					site_id BIGINT NOT NULL,
					base_currency VARCHAR(3) NOT NULL,
					target_currency VARCHAR(3) NOT NULL,
					rate NUMERIC(18, 8) NOT NULL,
					source VARCHAR(64) NOT NULL DEFAULT 'manual',
					updated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
					CONSTRAINT uniq_ecom_exchange_rate_pair UNIQUE (site_id, base_currency, target_currency)
				)
			SQL);
	}

	public function down(Schema $schema): void
	{
		$this->addSql('DROP TABLE IF EXISTS ecommerce_exchange_rates');
		$this->addSql('DROP TABLE IF EXISTS ecommerce_currencies');
		$this->addSql('DROP TABLE IF EXISTS ecommerce_store_settings');
	}
}
