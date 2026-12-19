<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceBopis\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;

final class Version20261219162000 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Create BOPIS location config, pickup order, POS terminal, session, and terminal checkout tables.';
	}

	public function up(Schema $schema): void
	{
		$q = $this->connection->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($this->connection));

		$this->addSql(sprintf(
			'CREATE TABLE IF NOT EXISTS %s.ecommerce_bopis_locations (
				id BIGSERIAL PRIMARY KEY,
				site_id BIGINT NOT NULL,
				business_location_id BIGINT NOT NULL,
				warehouse_id BIGINT DEFAULT NULL,
				pickup_enabled BOOLEAN NOT NULL DEFAULT FALSE,
				pos_enabled BOOLEAN NOT NULL DEFAULT FALSE,
				prep_lead_time_minutes INTEGER NOT NULL DEFAULT 60,
				pickup_slot_duration_minutes INTEGER NOT NULL DEFAULT 30,
				max_orders_per_slot INTEGER DEFAULT NULL,
				max_advance_days INTEGER NOT NULL DEFAULT 14,
				pickup_hold_days INTEGER NOT NULL DEFAULT 7,
				pickup_fee_minor INTEGER NOT NULL DEFAULT 0,
				pickup_hours_override_json JSONB DEFAULT NULL,
				pickup_instructions TEXT DEFAULT NULL,
				updated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL
			)',
			$q,
		));
		$this->addSql(sprintf('CREATE UNIQUE INDEX IF NOT EXISTS uniq_ecom_bopis_loc_site_biz ON %s.ecommerce_bopis_locations (site_id, business_location_id)', $q));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_bopis_loc_site_enabled ON %s.ecommerce_bopis_locations (site_id, pickup_enabled)', $q));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_bopis_loc_site_warehouse ON %s.ecommerce_bopis_locations (site_id, warehouse_id)', $q));

		$this->addSql(sprintf(
			'CREATE TABLE IF NOT EXISTS %s.ecommerce_bopis_pickups (
				id BIGSERIAL PRIMARY KEY,
				site_id BIGINT NOT NULL,
				order_id BIGINT NOT NULL,
				order_number VARCHAR(64) NOT NULL,
				business_location_id BIGINT NOT NULL,
				warehouse_id BIGINT NOT NULL,
				state VARCHAR(32) NOT NULL,
				pickup_window_start TIMESTAMPTZ NOT NULL,
				pickup_window_end TIMESTAMPTZ NOT NULL,
				pickup_code_hash VARCHAR(64) NOT NULL,
				pickup_person_name VARCHAR(191) DEFAULT NULL,
				pickup_person_email VARCHAR(191) NOT NULL,
				ready_at TIMESTAMPTZ DEFAULT NULL,
				expires_at TIMESTAMPTZ DEFAULT NULL,
				picked_up_at TIMESTAMPTZ DEFAULT NULL,
				handed_over_by_user_id BIGINT DEFAULT NULL,
				notes TEXT DEFAULT NULL,
				created_at TIMESTAMPTZ NOT NULL
			)',
			$q,
		));
		$this->addSql(sprintf('CREATE UNIQUE INDEX IF NOT EXISTS uniq_ecom_bopis_pickup_site_order ON %s.ecommerce_bopis_pickups (site_id, order_id)', $q));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_bopis_pickup_site_loc_state ON %s.ecommerce_bopis_pickups (site_id, business_location_id, state)', $q));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_bopis_pickup_site_loc_window ON %s.ecommerce_bopis_pickups (site_id, business_location_id, pickup_window_start)', $q));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_bopis_pickup_state_expires ON %s.ecommerce_bopis_pickups (state, expires_at)', $q));

		$this->addSql(sprintf(
			'CREATE TABLE IF NOT EXISTS %s.ecommerce_pos_terminals (
				id BIGSERIAL PRIMARY KEY,
				site_id BIGINT NOT NULL,
				business_location_id BIGINT NOT NULL,
				warehouse_id BIGINT NOT NULL,
				name VARCHAR(128) NOT NULL,
				driver_code VARCHAR(32) NOT NULL,
				external_terminal_id VARCHAR(191) DEFAULT NULL,
				status VARCHAR(16) NOT NULL,
				last_seen_at TIMESTAMPTZ DEFAULT NULL,
				created_at TIMESTAMPTZ NOT NULL
			)',
			$q,
		));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_pos_term_site_loc ON %s.ecommerce_pos_terminals (site_id, business_location_id)', $q));
		$this->addSql(sprintf('CREATE UNIQUE INDEX IF NOT EXISTS uniq_ecom_pos_term_ext ON %s.ecommerce_pos_terminals (site_id, driver_code, external_terminal_id) WHERE external_terminal_id IS NOT NULL', $q));

		$this->addSql(sprintf(
			'CREATE TABLE IF NOT EXISTS %s.ecommerce_pos_sessions (
				id BIGSERIAL PRIMARY KEY,
				site_id BIGINT NOT NULL,
				business_location_id BIGINT NOT NULL,
				warehouse_id BIGINT NOT NULL,
				terminal_id BIGINT DEFAULT NULL,
				opened_by_user_id BIGINT NOT NULL,
				closed_by_user_id BIGINT DEFAULT NULL,
				status VARCHAR(16) NOT NULL,
				opening_cash_minor BIGINT NOT NULL,
				expected_cash_minor BIGINT NOT NULL,
				counted_cash_minor BIGINT DEFAULT NULL,
				currency_code VARCHAR(3) NOT NULL,
				opened_at TIMESTAMPTZ NOT NULL,
				closed_at TIMESTAMPTZ DEFAULT NULL,
				notes TEXT DEFAULT NULL
			)',
			$q,
		));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_pos_sess_site_loc_status ON %s.ecommerce_pos_sessions (site_id, business_location_id, status)', $q));

		$this->addSql(sprintf(
			'CREATE TABLE IF NOT EXISTS %s.ecommerce_pos_terminal_checkouts (
				id BIGSERIAL PRIMARY KEY,
				site_id BIGINT NOT NULL,
				pos_session_id BIGINT NOT NULL,
				terminal_id BIGINT NOT NULL,
				order_id BIGINT DEFAULT NULL,
				payment_transaction_id BIGINT DEFAULT NULL,
				driver_code VARCHAR(32) NOT NULL,
				idempotency_key VARCHAR(128) NOT NULL,
				external_checkout_id VARCHAR(191) DEFAULT NULL,
				state VARCHAR(24) NOT NULL,
				amount_minor BIGINT NOT NULL,
				currency_code VARCHAR(3) NOT NULL,
				tender_type VARCHAR(24) NOT NULL,
				cash_tendered_minor BIGINT DEFAULT NULL,
				cash_change_minor BIGINT DEFAULT NULL,
				failure_reason TEXT DEFAULT NULL,
				created_at TIMESTAMPTZ NOT NULL,
				completed_at TIMESTAMPTZ DEFAULT NULL
			)',
			$q,
		));
		$this->addSql(sprintf('CREATE UNIQUE INDEX IF NOT EXISTS uniq_ecom_pos_chk_site_idem ON %s.ecommerce_pos_terminal_checkouts (site_id, idempotency_key)', $q));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_pos_chk_site_ext ON %s.ecommerce_pos_terminal_checkouts (site_id, external_checkout_id)', $q));
	}

	public function down(Schema $schema): void
	{
		$q = $this->connection->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($this->connection));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s.ecommerce_pos_terminal_checkouts', $q));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s.ecommerce_pos_sessions', $q));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s.ecommerce_pos_terminals', $q));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s.ecommerce_bopis_pickups', $q));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s.ecommerce_bopis_locations', $q));
	}
}
