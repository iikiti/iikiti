<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceLoyalty\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;

final class Version20261227150000 extends AbstractMigration
{
	#[\Override]
	public function getDescription(): string
	{
		return 'Create ecommerce_loyalty_programs, tiers, accounts, ledger, lot_consumptions, and tier_history tables.';
	}

	#[\Override]
	public function up(Schema $schema): void
	{
		$q = $this->connection->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($this->connection));

		$this->addSql(sprintf(
			"CREATE TABLE IF NOT EXISTS %1\$s.ecommerce_loyalty_programs (
				id BIGSERIAL PRIMARY KEY,
				site_id BIGINT NOT NULL,
				enabled BOOLEAN NOT NULL DEFAULT FALSE,
				points_name VARCHAR(64) NOT NULL DEFAULT 'Points',
				base_currency_code VARCHAR(3) NOT NULL DEFAULT 'USD',
				earn_points_per_unit INT NOT NULL DEFAULT 100 CHECK (earn_points_per_unit >= 0),
				redeem_points_per_unit INT NOT NULL DEFAULT 100 CHECK (redeem_points_per_unit > 0),
				min_redeem_points INT NOT NULL DEFAULT 100 CHECK (min_redeem_points >= 0),
				max_redeem_percent SMALLINT NOT NULL DEFAULT 100 CHECK (max_redeem_percent BETWEEN 1 AND 100),
				earn_on_shipping BOOLEAN NOT NULL DEFAULT FALSE,
				earn_on_tax BOOLEAN NOT NULL DEFAULT FALSE,
				default_expiry_days INT DEFAULT NULL CHECK (default_expiry_days IS NULL OR default_expiry_days > 0),
				expiry_warning_days INT NOT NULL DEFAULT 14 CHECK (expiry_warning_days >= 0),
				tier_basis VARCHAR(16) NOT NULL DEFAULT 'points' CHECK (tier_basis IN ('points', 'spend_minor')),
				tier_evaluation_window_days INT DEFAULT 365 CHECK (tier_evaluation_window_days IS NULL OR tier_evaluation_window_days > 0),
				tier_grace_days INT NOT NULL DEFAULT 30 CHECK (tier_grace_days >= 0),
				milestone_signup_points INT NOT NULL DEFAULT 0 CHECK (milestone_signup_points >= 0),
				milestone_first_order_points INT NOT NULL DEFAULT 0 CHECK (milestone_first_order_points >= 0),
				verified_review_points INT NOT NULL DEFAULT 0 CHECK (verified_review_points >= 0),
				birthday_points INT NOT NULL DEFAULT 0 CHECK (birthday_points >= 0),
				birthday_min_account_age_days INT NOT NULL DEFAULT 30 CHECK (birthday_min_account_age_days >= 0),
				created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
				updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
				CONSTRAINT uniq_ecom_loyalty_program_site UNIQUE (site_id)
			)",
			$q,
		));

		$this->addSql(sprintf(
			"CREATE TABLE IF NOT EXISTS %1\$s.ecommerce_loyalty_tiers (
				id BIGSERIAL PRIMARY KEY,
				site_id BIGINT NOT NULL,
				slug VARCHAR(64) NOT NULL,
				name VARCHAR(128) NOT NULL,
				rank_order INT NOT NULL,
				threshold_value BIGINT NOT NULL CHECK (threshold_value >= 0),
				earn_multiplier_bps INT NOT NULL DEFAULT 10000 CHECK (earn_multiplier_bps BETWEEN 10000 AND 100000),
				user_group_id BIGINT DEFAULT NULL,
				benefits_json JSONB NOT NULL DEFAULT '[]'::jsonb,
				is_active BOOLEAN NOT NULL DEFAULT TRUE,
				created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
				updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
				CONSTRAINT uniq_ecom_loyalty_tier_site_slug UNIQUE (site_id, slug),
				CONSTRAINT uniq_ecom_loyalty_tier_site_rank UNIQUE (site_id, rank_order),
				CONSTRAINT fk_ecom_loyalty_tier_group FOREIGN KEY (user_group_id) REFERENCES %1\$s.object_identity(id) ON DELETE SET NULL
			)",
			$q,
		));

		$this->addSql(sprintf(
			'CREATE TABLE IF NOT EXISTS %1$s.ecommerce_loyalty_accounts (
				id BIGSERIAL PRIMARY KEY,
				site_id BIGINT NOT NULL,
				user_id BIGINT NOT NULL,
				balance_points BIGINT NOT NULL DEFAULT 0,
				lifetime_earned_points BIGINT NOT NULL DEFAULT 0 CHECK (lifetime_earned_points >= 0),
				lifetime_redeemed_points BIGINT NOT NULL DEFAULT 0 CHECK (lifetime_redeemed_points >= 0),
				current_tier_id BIGINT DEFAULT NULL,
				tier_qualified_at TIMESTAMPTZ DEFAULT NULL,
				tier_grace_until TIMESTAMPTZ DEFAULT NULL,
				birth_month SMALLINT DEFAULT NULL CHECK (birth_month IS NULL OR birth_month BETWEEN 1 AND 12),
				birth_day SMALLINT DEFAULT NULL CHECK (birth_day IS NULL OR birth_day BETWEEN 1 AND 31),
				birthday_locked_until TIMESTAMPTZ DEFAULT NULL,
				birthday_last_awarded_year SMALLINT DEFAULT NULL,
				created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
				updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
				CONSTRAINT uniq_ecom_loyalty_acc_site_user UNIQUE (site_id, user_id),
				CONSTRAINT fk_ecom_loyalty_acc_user FOREIGN KEY (user_id) REFERENCES %1$s.object_identity(id) ON DELETE CASCADE,
				CONSTRAINT fk_ecom_loyalty_acc_tier FOREIGN KEY (current_tier_id) REFERENCES %1$s.ecommerce_loyalty_tiers(id) ON DELETE SET NULL
			)',
			$q,
		));

		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_loyalty_acc_birthday ON %s.ecommerce_loyalty_accounts (site_id, birth_month, birth_day)', $q));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_loyalty_acc_grace ON %s.ecommerce_loyalty_accounts (site_id, tier_grace_until) WHERE tier_grace_until IS NOT NULL', $q));

		$this->addSql(sprintf(
			'CREATE TABLE IF NOT EXISTS %1$s.ecommerce_loyalty_ledger (
				id BIGSERIAL PRIMARY KEY,
				site_id BIGINT NOT NULL,
				account_id BIGINT NOT NULL,
				delta_points BIGINT NOT NULL CHECK (delta_points <> 0),
				balance_after_points BIGINT NOT NULL,
				remaining_points BIGINT NOT NULL DEFAULT 0 CHECK (remaining_points >= 0),
				qualifying_points BIGINT NOT NULL DEFAULT 0,
				qualifying_spend_minor BIGINT NOT NULL DEFAULT 0,
				reason VARCHAR(48) NOT NULL,
				reference_type VARCHAR(48) DEFAULT NULL,
				reference_id BIGINT DEFAULT NULL,
				expires_at TIMESTAMPTZ DEFAULT NULL,
				expiry_warned_at TIMESTAMPTZ DEFAULT NULL,
				metadata_json JSONB DEFAULT NULL,
				idempotency_key VARCHAR(128) NOT NULL,
				created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
				CONSTRAINT uniq_ecom_loyalty_ledger_idempotency UNIQUE (site_id, idempotency_key),
				CONSTRAINT fk_ecom_loyalty_ledger_acc FOREIGN KEY (account_id) REFERENCES %1$s.ecommerce_loyalty_accounts(id) ON DELETE CASCADE
			)',
			$q,
		));

		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_loyalty_ledger_acc ON %s.ecommerce_loyalty_ledger (site_id, account_id, created_at DESC)', $q));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_loyalty_ledger_ref ON %s.ecommerce_loyalty_ledger (site_id, reference_type, reference_id)', $q));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_loyalty_ledger_fifo ON %s.ecommerce_loyalty_ledger (site_id, account_id, expires_at ASC, id ASC) WHERE remaining_points > 0', $q));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_loyalty_ledger_expiring ON %s.ecommerce_loyalty_ledger (expires_at) WHERE remaining_points > 0 AND expires_at IS NOT NULL', $q));

		$this->addSql(sprintf(
			'CREATE TABLE IF NOT EXISTS %1$s.ecommerce_loyalty_lot_consumptions (
				id BIGSERIAL PRIMARY KEY,
				site_id BIGINT NOT NULL,
				debit_ledger_id BIGINT NOT NULL,
				earn_ledger_id BIGINT NOT NULL,
				consumed_points BIGINT NOT NULL CHECK (consumed_points > 0),
				created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
				CONSTRAINT fk_ecom_loyalty_cons_debit FOREIGN KEY (debit_ledger_id) REFERENCES %1$s.ecommerce_loyalty_ledger(id) ON DELETE CASCADE,
				CONSTRAINT fk_ecom_loyalty_cons_earn FOREIGN KEY (earn_ledger_id) REFERENCES %1$s.ecommerce_loyalty_ledger(id) ON DELETE CASCADE
			)',
			$q,
		));

		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_loyalty_cons_debit ON %s.ecommerce_loyalty_lot_consumptions (debit_ledger_id)', $q));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_loyalty_cons_earn ON %s.ecommerce_loyalty_lot_consumptions (earn_ledger_id)', $q));

		$this->addSql(sprintf(
			'CREATE TABLE IF NOT EXISTS %1$s.ecommerce_loyalty_tier_history (
				id BIGSERIAL PRIMARY KEY,
				site_id BIGINT NOT NULL,
				account_id BIGINT NOT NULL,
				from_tier_id BIGINT DEFAULT NULL,
				to_tier_id BIGINT DEFAULT NULL,
				qualifying_value BIGINT NOT NULL,
				reason VARCHAR(48) NOT NULL,
				created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
				CONSTRAINT fk_ecom_loyalty_th_acc FOREIGN KEY (account_id) REFERENCES %1$s.ecommerce_loyalty_accounts(id) ON DELETE CASCADE,
				CONSTRAINT fk_ecom_loyalty_th_from FOREIGN KEY (from_tier_id) REFERENCES %1$s.ecommerce_loyalty_tiers(id) ON DELETE SET NULL,
				CONSTRAINT fk_ecom_loyalty_th_to FOREIGN KEY (to_tier_id) REFERENCES %1$s.ecommerce_loyalty_tiers(id) ON DELETE SET NULL
			)',
			$q,
		));

		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_loyalty_tier_hist_acc ON %s.ecommerce_loyalty_tier_history (site_id, account_id, created_at DESC)', $q));
	}

	#[\Override]
	public function down(Schema $schema): void
	{
		$q = $this->connection->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($this->connection));

		$this->addSql(sprintf('DROP TABLE IF EXISTS %s.ecommerce_loyalty_tier_history', $q));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s.ecommerce_loyalty_lot_consumptions', $q));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s.ecommerce_loyalty_ledger', $q));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s.ecommerce_loyalty_accounts', $q));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s.ecommerce_loyalty_tiers', $q));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s.ecommerce_loyalty_programs', $q));
	}
}
