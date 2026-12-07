<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCheckout\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;

final class Version20261206162000 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Create iikiti-ecommerce-checkout runtime tables (carts, cart_items, order_items, order_adjustments, refunds, digital_entitlements).';
	}

	public function up(Schema $schema): void
	{
		$qSchema = $this->connection->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($this->connection));

		$this->addSql(sprintf(<<<'SQL'
				CREATE TABLE IF NOT EXISTS %1$s.ecommerce_carts (
					id BIGSERIAL PRIMARY KEY,
					site_id BIGINT NOT NULL,
					user_id BIGINT DEFAULT NULL REFERENCES %1$s.object_identity(id) ON DELETE SET NULL,
					guest_token_hash VARCHAR(64) DEFAULT NULL,
					currency_code VARCHAR(3) NOT NULL DEFAULT 'USD',
					applied_coupon_code VARCHAR(64) DEFAULT NULL,
					expires_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
					updated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL
				)
			SQL, $qSchema));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_cart_site_user ON %s.ecommerce_carts (site_id, user_id)', $qSchema));

		$this->addSql(sprintf(<<<'SQL'
				CREATE TABLE IF NOT EXISTS %1$s.ecommerce_cart_items (
					id BIGSERIAL PRIMARY KEY,
					cart_id BIGINT NOT NULL REFERENCES %1$s.ecommerce_carts(id) ON DELETE CASCADE,
					variant_id BIGINT NOT NULL,
					quantity INTEGER NOT NULL CHECK (quantity >= 1),
					unit_price_minor BIGINT NOT NULL DEFAULT 0
				)
			SQL, $qSchema));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_cart_item_cart ON %s.ecommerce_cart_items (cart_id)', $qSchema));

		$this->addSql(sprintf(<<<'SQL'
				CREATE TABLE IF NOT EXISTS %1$s.ecommerce_order_items (
					id BIGSERIAL PRIMARY KEY,
					order_id BIGINT NOT NULL REFERENCES %1$s.ecommerce_orders(id) ON DELETE CASCADE,
					variant_id BIGINT NOT NULL,
					sku VARCHAR(64) NOT NULL,
					title VARCHAR(191) NOT NULL,
					quantity INTEGER NOT NULL CHECK (quantity >= 1),
					unit_price_minor BIGINT NOT NULL,
					total_minor BIGINT NOT NULL
				)
			SQL, $qSchema));

		$this->addSql(sprintf(<<<'SQL'
				CREATE TABLE IF NOT EXISTS %1$s.ecommerce_order_adjustments (
					id BIGSERIAL PRIMARY KEY,
					order_id BIGINT NOT NULL REFERENCES %1$s.ecommerce_orders(id) ON DELETE CASCADE,
					type VARCHAR(32) NOT NULL,
					label VARCHAR(191) NOT NULL,
					amount_minor BIGINT NOT NULL
				)
			SQL, $qSchema));

		$this->addSql(sprintf(<<<'SQL'
				CREATE TABLE IF NOT EXISTS %1$s.ecommerce_refunds (
					id BIGSERIAL PRIMARY KEY,
					site_id BIGINT NOT NULL,
					order_id BIGINT NOT NULL REFERENCES %1$s.ecommerce_orders(id) ON DELETE CASCADE,
					payment_transaction_id BIGINT NOT NULL,
					idempotency_key VARCHAR(128) NOT NULL,
					amount_minor BIGINT NOT NULL CHECK (amount_minor > 0),
					currency_code VARCHAR(3) NOT NULL,
					state VARCHAR(32) NOT NULL DEFAULT 'pending',
					reason TEXT DEFAULT NULL,
					created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
					CONSTRAINT uniq_ecom_refund_idempotency UNIQUE (site_id, idempotency_key)
				)
			SQL, $qSchema));

		$this->addSql(sprintf(<<<'SQL'
				CREATE TABLE IF NOT EXISTS %1$s.ecommerce_digital_entitlements (
					id BIGSERIAL PRIMARY KEY,
					site_id BIGINT NOT NULL,
					order_id BIGINT NOT NULL REFERENCES %1$s.ecommerce_orders(id) ON DELETE CASCADE,
					user_id BIGINT DEFAULT NULL REFERENCES %1$s.object_identity(id) ON DELETE SET NULL,
					asset_id BIGINT NOT NULL,
					download_count INTEGER NOT NULL DEFAULT 0,
					max_downloads INTEGER NOT NULL DEFAULT 5,
					expires_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL
				)
			SQL, $qSchema));
	}

	public function down(Schema $schema): void
	{
		$qSchema = $this->connection->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($this->connection));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s.ecommerce_digital_entitlements', $qSchema));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s.ecommerce_refunds', $qSchema));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s.ecommerce_order_adjustments', $qSchema));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s.ecommerce_order_items', $qSchema));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s.ecommerce_cart_items', $qSchema));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s.ecommerce_carts', $qSchema));
	}
}
