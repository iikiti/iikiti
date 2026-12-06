<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommercePromotions\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;

final class Version20261206143000 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Create iikiti-ecommerce-promotions tables (price lists, promotions, coupons, redemptions).';
	}

	public function up(Schema $schema): void
	{
		$qSchema = $this->connection->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($this->connection));

		$this->addSql(sprintf(<<<'SQL'
				CREATE TABLE IF NOT EXISTS %1$s.ecommerce_price_lists (
					id BIGSERIAL PRIMARY KEY,
					site_id BIGINT NOT NULL,
					name VARCHAR(191) NOT NULL,
					user_group_id BIGINT DEFAULT NULL REFERENCES %1$s.object_identity(id) ON DELETE SET NULL,
					currency_code VARCHAR(3) NOT NULL DEFAULT 'USD',
					priority INTEGER NOT NULL DEFAULT 0,
					enabled BOOLEAN NOT NULL DEFAULT TRUE,
					starts_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
					ends_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL
				)
			SQL, $qSchema));

		$this->addSql(sprintf(<<<'SQL'
				CREATE TABLE IF NOT EXISTS %1$s.ecommerce_price_list_entries (
					id BIGSERIAL PRIMARY KEY,
					price_list_id BIGINT NOT NULL REFERENCES %1$s.ecommerce_price_lists(id) ON DELETE CASCADE,
					variant_id BIGINT NOT NULL,
					min_quantity INTEGER NOT NULL DEFAULT 1,
					unit_price_minor BIGINT NOT NULL
				)
			SQL, $qSchema));

		$this->addSql(sprintf(<<<'SQL'
				CREATE TABLE IF NOT EXISTS %1$s.ecommerce_promotions (
					id BIGSERIAL PRIMARY KEY,
					site_id BIGINT NOT NULL,
					name VARCHAR(191) NOT NULL,
					priority INTEGER NOT NULL DEFAULT 0,
					exclusive BOOLEAN NOT NULL DEFAULT FALSE,
					enabled BOOLEAN NOT NULL DEFAULT TRUE,
					rules_json JSONB NOT NULL DEFAULT '[]'::jsonb,
					actions_json JSONB NOT NULL DEFAULT '[]'::jsonb,
					starts_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
					ends_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL
				)
			SQL, $qSchema));

		$this->addSql(sprintf(<<<'SQL'
				CREATE TABLE IF NOT EXISTS %1$s.ecommerce_coupons (
					id BIGSERIAL PRIMARY KEY,
					site_id BIGINT NOT NULL,
					promotion_id BIGINT NOT NULL REFERENCES %1$s.ecommerce_promotions(id) ON DELETE CASCADE,
					code_normalized VARCHAR(64) NOT NULL,
					max_uses INTEGER DEFAULT NULL,
					max_uses_per_customer INTEGER DEFAULT NULL,
					used_count INTEGER NOT NULL DEFAULT 0,
					enabled BOOLEAN NOT NULL DEFAULT TRUE,
					CONSTRAINT uniq_ecom_coupon_site_code UNIQUE (site_id, code_normalized)
				)
			SQL, $qSchema));

		$this->addSql(sprintf(<<<'SQL'
				CREATE TABLE IF NOT EXISTS %1$s.ecommerce_promotion_redemptions (
					id BIGSERIAL PRIMARY KEY,
					site_id BIGINT NOT NULL,
					coupon_id BIGINT NOT NULL REFERENCES %1$s.ecommerce_coupons(id) ON DELETE CASCADE,
					order_id BIGINT NOT NULL,
					customer_key VARCHAR(128) NOT NULL,
					customer_email_hash VARCHAR(64) DEFAULT NULL,
					redeemed_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL
				)
			SQL, $qSchema));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_redemption_coupon_customer ON %s.ecommerce_promotion_redemptions (coupon_id, customer_key)', $qSchema));
	}

	public function down(Schema $schema): void
	{
		$qSchema = $this->connection->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($this->connection));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s.ecommerce_promotion_redemptions', $qSchema));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s.ecommerce_coupons', $qSchema));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s.ecommerce_promotions', $qSchema));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s.ecommerce_price_list_entries', $qSchema));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s.ecommerce_price_lists', $qSchema));
	}
}
