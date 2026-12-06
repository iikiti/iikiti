<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceShipping\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;

final class Version20261206145000 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Create iikiti-ecommerce-shipping tables (zones, methods, shipments, items, tracking events).';
	}

	public function up(Schema $schema): void
	{
		$qSchema = $this->connection->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($this->connection));

		$this->addSql(sprintf(<<<'SQL'
				CREATE TABLE IF NOT EXISTS %1$s.ecommerce_shipping_zones (
					id BIGSERIAL PRIMARY KEY,
					site_id BIGINT NOT NULL,
					code VARCHAR(64) NOT NULL,
					name VARCHAR(191) NOT NULL,
					countries_json JSONB NOT NULL DEFAULT '[]'::jsonb,
					CONSTRAINT uniq_ecom_ship_zone_site_code UNIQUE (site_id, code)
				)
			SQL, $qSchema));

		$this->addSql(sprintf(<<<'SQL'
				CREATE TABLE IF NOT EXISTS %1$s.ecommerce_shipping_methods (
					id BIGSERIAL PRIMARY KEY,
					site_id BIGINT NOT NULL,
					zone_id BIGINT NOT NULL REFERENCES %1$s.ecommerce_shipping_zones(id) ON DELETE CASCADE,
					code VARCHAR(64) NOT NULL,
					name VARCHAR(191) NOT NULL,
					calculator_type VARCHAR(64) NOT NULL,
					config_json JSONB NOT NULL DEFAULT '{}'::jsonb,
					enabled BOOLEAN NOT NULL DEFAULT TRUE,
					CONSTRAINT uniq_ecom_ship_method_site_code UNIQUE (site_id, code)
				)
			SQL, $qSchema));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_ship_method_zone ON %s.ecommerce_shipping_methods (zone_id)', $qSchema));

		$this->addSql(sprintf(<<<'SQL'
				CREATE TABLE IF NOT EXISTS %1$s.ecommerce_shipments (
					id BIGSERIAL PRIMARY KEY,
					site_id BIGINT NOT NULL,
					order_id BIGINT NOT NULL,
					warehouse_id BIGINT DEFAULT NULL,
					carrier_code VARCHAR(64) DEFAULT NULL,
					tracking_number VARCHAR(191) DEFAULT NULL,
					state VARCHAR(32) NOT NULL DEFAULT 'pending',
					created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL
				)
			SQL, $qSchema));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_shipment_order ON %s.ecommerce_shipments (site_id, order_id)', $qSchema));
	}

	public function down(Schema $schema): void
	{
		$qSchema = $this->connection->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($this->connection));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s.ecommerce_shipments', $qSchema));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s.ecommerce_shipping_methods', $qSchema));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s.ecommerce_shipping_zones', $qSchema));
	}
}
