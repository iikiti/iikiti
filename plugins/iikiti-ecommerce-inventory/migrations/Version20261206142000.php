<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceInventory\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261206142000 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Create iikiti-ecommerce-inventory tables (warehouses, inventory items, ledger, stock reservations).';
	}

	public function up(Schema $schema): void
	{
		$this->addSql(<<<'SQL'
				CREATE TABLE IF NOT EXISTS ecommerce_warehouses (
					id BIGSERIAL PRIMARY KEY,
					site_id BIGINT NOT NULL,
					code VARCHAR(64) NOT NULL,
					name VARCHAR(191) NOT NULL,
					priority INTEGER NOT NULL DEFAULT 0,
					enabled BOOLEAN NOT NULL DEFAULT TRUE,
					contact_email VARCHAR(191) DEFAULT NULL,
					contact_phone VARCHAR(64) DEFAULT NULL,
					CONSTRAINT uniq_ecom_warehouse_site_code UNIQUE (site_id, code)
				)
			SQL);

		$this->addSql(<<<'SQL'
				CREATE TABLE IF NOT EXISTS ecommerce_inventory_items (
					id BIGSERIAL PRIMARY KEY,
					site_id BIGINT NOT NULL,
					warehouse_id BIGINT NOT NULL REFERENCES ecommerce_warehouses(id) ON DELETE CASCADE,
					variant_id BIGINT NOT NULL,
					on_hand INTEGER NOT NULL DEFAULT 0,
					reserved INTEGER NOT NULL DEFAULT 0,
					low_stock_threshold INTEGER NOT NULL DEFAULT 5,
					CONSTRAINT uniq_ecom_inv_warehouse_variant UNIQUE (warehouse_id, variant_id)
				)
			SQL);
		$this->addSql('CREATE INDEX IF NOT EXISTS idx_ecom_inv_site_variant ON ecommerce_inventory_items (site_id, variant_id)');

		$this->addSql(<<<'SQL'
				CREATE TABLE IF NOT EXISTS ecommerce_inventory_ledger (
					id BIGSERIAL PRIMARY KEY,
					site_id BIGINT NOT NULL,
					warehouse_id BIGINT NOT NULL REFERENCES ecommerce_warehouses(id) ON DELETE CASCADE,
					variant_id BIGINT NOT NULL,
					delta INTEGER NOT NULL,
					reason VARCHAR(64) NOT NULL,
					reference_type VARCHAR(64) DEFAULT NULL,
					reference_id BIGINT DEFAULT NULL,
					created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL
				)
			SQL);

		$this->addSql(<<<'SQL'
				CREATE TABLE IF NOT EXISTS ecommerce_stock_reservations (
					id BIGSERIAL PRIMARY KEY,
					site_id BIGINT NOT NULL,
					warehouse_id BIGINT NOT NULL REFERENCES ecommerce_warehouses(id) ON DELETE CASCADE,
					variant_id BIGINT NOT NULL,
					quantity INTEGER NOT NULL,
					owner_type VARCHAR(32) NOT NULL,
					owner_id BIGINT NOT NULL,
					status VARCHAR(32) NOT NULL DEFAULT 'active',
					expires_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
					created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL
				)
			SQL);
		$this->addSql('CREATE INDEX IF NOT EXISTS idx_ecom_res_expiry ON ecommerce_stock_reservations (status, expires_at)');
	}

	public function down(Schema $schema): void
	{
		$this->addSql('DROP TABLE IF EXISTS ecommerce_stock_reservations');
		$this->addSql('DROP TABLE IF EXISTS ecommerce_inventory_ledger');
		$this->addSql('DROP TABLE IF EXISTS ecommerce_inventory_items');
		$this->addSql('DROP TABLE IF EXISTS ecommerce_warehouses');
	}
}
