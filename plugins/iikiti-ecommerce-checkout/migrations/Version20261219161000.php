<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCheckout\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;

final class Version20261219161000 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Add fulfillment mode, shipping method, and pickup location/window columns to ecommerce_carts and ecommerce_orders.';
	}

	public function up(Schema $schema): void
	{
		$q = $this->connection->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($this->connection));
		$this->addSql(sprintf("ALTER TABLE %s.ecommerce_carts ADD COLUMN IF NOT EXISTS fulfillment_mode VARCHAR(16) NOT NULL DEFAULT 'shipping'", $q));
		$this->addSql(sprintf('ALTER TABLE %s.ecommerce_carts ADD COLUMN IF NOT EXISTS shipping_method_code VARCHAR(64) DEFAULT NULL', $q));
		$this->addSql(sprintf('ALTER TABLE %s.ecommerce_carts ADD COLUMN IF NOT EXISTS pickup_location_id BIGINT DEFAULT NULL', $q));
		$this->addSql(sprintf('ALTER TABLE %s.ecommerce_carts ADD COLUMN IF NOT EXISTS pickup_window_start TIMESTAMPTZ DEFAULT NULL', $q));
		$this->addSql(sprintf('ALTER TABLE %s.ecommerce_carts ADD COLUMN IF NOT EXISTS pickup_window_end TIMESTAMPTZ DEFAULT NULL', $q));

		$this->addSql(sprintf("ALTER TABLE %s.ecommerce_orders ADD COLUMN IF NOT EXISTS fulfillment_mode VARCHAR(16) NOT NULL DEFAULT 'shipping'", $q));
		$this->addSql(sprintf("ALTER TABLE %s.ecommerce_orders ADD COLUMN IF NOT EXISTS sales_channel VARCHAR(16) NOT NULL DEFAULT 'online'", $q));
		$this->addSql(sprintf('ALTER TABLE %s.ecommerce_orders ADD COLUMN IF NOT EXISTS shipping_method_code VARCHAR(64) DEFAULT NULL', $q));
		$this->addSql(sprintf('ALTER TABLE %s.ecommerce_orders ADD COLUMN IF NOT EXISTS shipping_address_json JSONB DEFAULT NULL', $q));
		$this->addSql(sprintf('ALTER TABLE %s.ecommerce_orders ADD COLUMN IF NOT EXISTS pickup_location_id BIGINT DEFAULT NULL', $q));
		$this->addSql(sprintf('ALTER TABLE %s.ecommerce_orders ADD COLUMN IF NOT EXISTS pickup_window_start TIMESTAMPTZ DEFAULT NULL', $q));
		$this->addSql(sprintf('ALTER TABLE %s.ecommerce_orders ADD COLUMN IF NOT EXISTS pickup_window_end TIMESTAMPTZ DEFAULT NULL', $q));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_orders_site_fulfillment ON %s.ecommerce_orders (site_id, fulfillment_mode, state)', $q));
	}

	public function down(Schema $schema): void
	{
		$q = $this->connection->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($this->connection));
		$this->addSql(sprintf('DROP INDEX IF EXISTS %s.idx_ecom_orders_site_fulfillment', $q));
		$this->addSql(sprintf('ALTER TABLE %s.ecommerce_orders DROP COLUMN IF EXISTS pickup_window_end', $q));
		$this->addSql(sprintf('ALTER TABLE %s.ecommerce_orders DROP COLUMN IF EXISTS pickup_window_start', $q));
		$this->addSql(sprintf('ALTER TABLE %s.ecommerce_orders DROP COLUMN IF EXISTS pickup_location_id', $q));
		$this->addSql(sprintf('ALTER TABLE %s.ecommerce_orders DROP COLUMN IF EXISTS shipping_address_json', $q));
		$this->addSql(sprintf('ALTER TABLE %s.ecommerce_orders DROP COLUMN IF EXISTS shipping_method_code', $q));
		$this->addSql(sprintf('ALTER TABLE %s.ecommerce_orders DROP COLUMN IF EXISTS sales_channel', $q));
		$this->addSql(sprintf('ALTER TABLE %s.ecommerce_orders DROP COLUMN IF EXISTS fulfillment_mode', $q));

		$this->addSql(sprintf('ALTER TABLE %s.ecommerce_carts DROP COLUMN IF EXISTS pickup_window_end', $q));
		$this->addSql(sprintf('ALTER TABLE %s.ecommerce_carts DROP COLUMN IF EXISTS pickup_window_start', $q));
		$this->addSql(sprintf('ALTER TABLE %s.ecommerce_carts DROP COLUMN IF EXISTS pickup_location_id', $q));
		$this->addSql(sprintf('ALTER TABLE %s.ecommerce_carts DROP COLUMN IF EXISTS shipping_method_code', $q));
		$this->addSql(sprintf('ALTER TABLE %s.ecommerce_carts DROP COLUMN IF EXISTS fulfillment_mode', $q));
	}
}
