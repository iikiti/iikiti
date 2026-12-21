<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommercePromotions\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;

final class Version20261220192000 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Add ecommerce_account_types and ecommerce_account_type_assignments tables, plus nullable account_type_id on ecommerce_price_lists.';
	}

	public function up(Schema $schema): void
	{
		$qSchema = $this->connection->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($this->connection));

		$this->addSql(sprintf(
			<<<'SQL'
					CREATE TABLE IF NOT EXISTS %1$s.ecommerce_account_types (
						id BIGSERIAL PRIMARY KEY,
						site_id BIGINT NOT NULL,
						code VARCHAR(64) NOT NULL,
						name VARCHAR(120) NOT NULL,
						description TEXT DEFAULT NULL,
						segment VARCHAR(16) NOT NULL DEFAULT 'any',
						badge_label VARCHAR(64) DEFAULT NULL,
						user_group_id BIGINT DEFAULT NULL,
						default_discount_bps INTEGER NOT NULL DEFAULT 0,
						discount_stacking_mode VARCHAR(32) NOT NULL DEFAULT 'fallback_only',
						allow_coupons BOOLEAN NOT NULL DEFAULT TRUE,
						tax_exempt_eligible BOOLEAN NOT NULL DEFAULT FALSE,
						selectable_on_application BOOLEAN NOT NULL DEFAULT FALSE,
						priority INTEGER NOT NULL DEFAULT 0,
						enabled BOOLEAN NOT NULL DEFAULT TRUE,
						created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
						updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
						CONSTRAINT uniq_ecom_account_type_site_code UNIQUE (site_id, code),
						CONSTRAINT chk_ecom_account_type_segment CHECK (segment IN ('b2c', 'b2b', 'any')),
						CONSTRAINT chk_ecom_account_type_bps CHECK (default_discount_bps >= 0 AND default_discount_bps <= 10000),
						CONSTRAINT chk_ecom_account_type_stack CHECK (discount_stacking_mode IN ('fallback_only', 'best_price', 'stack_on_price_list'))
					)
				SQL,
			$qSchema,
		));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_account_type_lookup ON %s.ecommerce_account_types (site_id, enabled, priority DESC)', $qSchema));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_account_type_group ON %s.ecommerce_account_types (site_id, user_group_id)', $qSchema));

		$this->addSql(sprintf(
			<<<'SQL'
					CREATE TABLE IF NOT EXISTS %1$s.ecommerce_account_type_assignments (
						id BIGSERIAL PRIMARY KEY,
						site_id BIGINT NOT NULL,
						user_id BIGINT NOT NULL,
						account_type_id BIGINT NOT NULL REFERENCES %1$s.ecommerce_account_types(id) ON DELETE CASCADE,
						assigned_by_user_id BIGINT DEFAULT NULL,
						assigned_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
						expires_at TIMESTAMPTZ DEFAULT NULL,
						CONSTRAINT uniq_ecom_account_assign_site_user UNIQUE (site_id, user_id)
					)
				SQL,
			$qSchema,
		));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_account_assign_type ON %s.ecommerce_account_type_assignments (site_id, account_type_id)', $qSchema));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_account_assign_expires ON %s.ecommerce_account_type_assignments (expires_at) WHERE expires_at IS NOT NULL', $qSchema));

		$this->addSql(sprintf('ALTER TABLE %1$s.ecommerce_price_lists ADD COLUMN IF NOT EXISTS account_type_id BIGINT DEFAULT NULL REFERENCES %1$s.ecommerce_account_types(id) ON DELETE SET NULL', $qSchema));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_price_lists_account_type ON %s.ecommerce_price_lists (site_id, account_type_id, enabled)', $qSchema));
	}

	public function down(Schema $schema): void
	{
		$qSchema = $this->connection->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($this->connection));

		$this->addSql(sprintf('DROP INDEX IF EXISTS %s.idx_ecom_price_lists_account_type', $qSchema));
		$this->addSql(sprintf('ALTER TABLE %s.ecommerce_price_lists DROP COLUMN IF EXISTS account_type_id', $qSchema));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s.ecommerce_account_type_assignments', $qSchema));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s.ecommerce_account_types', $qSchema));
	}
}
