<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommercePromotions\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;

final class Version20261206160000 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Extend ecommerce_coupons (date window, AND/OR restriction AST, stacking), ecommerce_promotion_redemptions (single-use partial unique index), and ecommerce_price_list_entries (bulk quantity/amount tiers).';
	}

	public function up(Schema $schema): void
	{
		$qSchema = $this->connection->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($this->connection));

		$this->addSql(sprintf('ALTER TABLE %s.ecommerce_coupons ADD COLUMN IF NOT EXISTS starts_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL', $qSchema));
		$this->addSql(sprintf('ALTER TABLE %s.ecommerce_coupons ADD COLUMN IF NOT EXISTS expires_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL', $qSchema));
		$this->addSql(sprintf('ALTER TABLE %s.ecommerce_coupons ADD COLUMN IF NOT EXISTS require_authenticated_identity BOOLEAN NOT NULL DEFAULT TRUE', $qSchema));
		$this->addSql(sprintf('ALTER TABLE %s.ecommerce_coupons ADD COLUMN IF NOT EXISTS restriction_expression_json JSONB DEFAULT NULL', $qSchema));
		$this->addSql(sprintf('ALTER TABLE %s.ecommerce_coupons ADD COLUMN IF NOT EXISTS allow_stack_with_price_lists BOOLEAN DEFAULT NULL', $qSchema));

		$this->addSql(sprintf('ALTER TABLE %s.ecommerce_promotion_redemptions ADD COLUMN IF NOT EXISTS enforce_single_use BOOLEAN NOT NULL DEFAULT FALSE', $qSchema));
		$this->addSql(sprintf('CREATE UNIQUE INDEX IF NOT EXISTS uniq_ecom_redemption_single_use ON %s.ecommerce_promotion_redemptions (coupon_id, customer_key) WHERE enforce_single_use = TRUE', $qSchema));

		$this->addSql(sprintf("ALTER TABLE %s.ecommerce_price_list_entries ADD COLUMN IF NOT EXISTS scope_type VARCHAR(32) NOT NULL DEFAULT 'variant'", $qSchema));
		$this->addSql(sprintf('ALTER TABLE %s.ecommerce_price_list_entries ADD COLUMN IF NOT EXISTS scope_id BIGINT DEFAULT NULL', $qSchema));
		$this->addSql(sprintf('ALTER TABLE %s.ecommerce_price_list_entries ADD COLUMN IF NOT EXISTS max_quantity INTEGER DEFAULT NULL', $qSchema));
		$this->addSql(sprintf('ALTER TABLE %s.ecommerce_price_list_entries ADD COLUMN IF NOT EXISTS min_subtotal_minor BIGINT DEFAULT NULL', $qSchema));
		$this->addSql(sprintf("ALTER TABLE %s.ecommerce_price_list_entries ADD COLUMN IF NOT EXISTS discount_type VARCHAR(32) NOT NULL DEFAULT 'fixed_unit_price'", $qSchema));
		$this->addSql(sprintf('ALTER TABLE %s.ecommerce_price_list_entries ADD COLUMN IF NOT EXISTS percentage_bps INTEGER DEFAULT NULL', $qSchema));
		$this->addSql(sprintf('ALTER TABLE %s.ecommerce_price_list_entries ALTER COLUMN variant_id DROP NOT NULL', $qSchema));
		$this->addSql(sprintf('ALTER TABLE %s.ecommerce_price_list_entries ALTER COLUMN unit_price_minor DROP NOT NULL', $qSchema));
		$this->addSql(sprintf('ALTER TABLE %s.ecommerce_price_list_entries DROP CONSTRAINT IF EXISTS chk_ecom_ple_max_qty', $qSchema));
		$this->addSql(sprintf('ALTER TABLE %s.ecommerce_price_list_entries ADD CONSTRAINT chk_ecom_ple_max_qty CHECK (max_quantity IS NULL OR max_quantity >= min_quantity)', $qSchema));
		$this->addSql(sprintf('ALTER TABLE %s.ecommerce_price_list_entries DROP CONSTRAINT IF EXISTS chk_ecom_ple_pct_bps', $qSchema));
		$this->addSql(sprintf('ALTER TABLE %s.ecommerce_price_list_entries ADD CONSTRAINT chk_ecom_ple_pct_bps CHECK (percentage_bps IS NULL OR (percentage_bps >= 0 AND percentage_bps <= 10000))', $qSchema));
	}

	public function down(Schema $schema): void
	{
		$qSchema = $this->connection->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($this->connection));

		$this->addSql(sprintf('ALTER TABLE %s.ecommerce_price_list_entries DROP CONSTRAINT IF EXISTS chk_ecom_ple_pct_bps', $qSchema));
		$this->addSql(sprintf('ALTER TABLE %s.ecommerce_price_list_entries DROP CONSTRAINT IF EXISTS chk_ecom_ple_max_qty', $qSchema));
		$this->addSql(sprintf('ALTER TABLE %s.ecommerce_price_list_entries DROP COLUMN IF EXISTS percentage_bps', $qSchema));
		$this->addSql(sprintf('ALTER TABLE %s.ecommerce_price_list_entries DROP COLUMN IF EXISTS discount_type', $qSchema));
		$this->addSql(sprintf('ALTER TABLE %s.ecommerce_price_list_entries DROP COLUMN IF EXISTS min_subtotal_minor', $qSchema));
		$this->addSql(sprintf('ALTER TABLE %s.ecommerce_price_list_entries DROP COLUMN IF EXISTS max_quantity', $qSchema));
		$this->addSql(sprintf('ALTER TABLE %s.ecommerce_price_list_entries DROP COLUMN IF EXISTS scope_id', $qSchema));
		$this->addSql(sprintf('ALTER TABLE %s.ecommerce_price_list_entries DROP COLUMN IF EXISTS scope_type', $qSchema));

		$this->addSql(sprintf('DROP INDEX IF EXISTS %s.uniq_ecom_redemption_single_use', $qSchema));
		$this->addSql(sprintf('ALTER TABLE %s.ecommerce_promotion_redemptions DROP COLUMN IF EXISTS enforce_single_use', $qSchema));

		$this->addSql(sprintf('ALTER TABLE %s.ecommerce_coupons DROP COLUMN IF EXISTS allow_stack_with_price_lists', $qSchema));
		$this->addSql(sprintf('ALTER TABLE %s.ecommerce_coupons DROP COLUMN IF EXISTS restriction_expression_json', $qSchema));
		$this->addSql(sprintf('ALTER TABLE %s.ecommerce_coupons DROP COLUMN IF EXISTS require_authenticated_identity', $qSchema));
		$this->addSql(sprintf('ALTER TABLE %s.ecommerce_coupons DROP COLUMN IF EXISTS expires_at', $qSchema));
		$this->addSql(sprintf('ALTER TABLE %s.ecommerce_coupons DROP COLUMN IF EXISTS starts_at', $qSchema));
	}
}
