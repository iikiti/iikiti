<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceGiftCards\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261213120000 extends AbstractMigration
{
	#[\Override]
	public function getDescription(): string
	{
		return 'Create ecommerce_gift_cards, ecommerce_store_credit_accounts, and ecommerce_credit_ledger tables.';
	}

	#[\Override]
	public function up(Schema $schema): void
	{
		$this->addSql('CREATE TABLE IF NOT EXISTS ecommerce_gift_cards (
			id BIGSERIAL PRIMARY KEY,
			site_id BIGINT NOT NULL,
			code_hash VARCHAR(64) NOT NULL,
			code_last4 VARCHAR(4) NOT NULL,
			currency_code VARCHAR(3) NOT NULL,
			initial_amount_minor BIGINT NOT NULL CHECK (initial_amount_minor > 0),
			balance_minor BIGINT NOT NULL CHECK (balance_minor >= 0),
			status VARCHAR(32) NOT NULL DEFAULT \'active\',
			recipient_email VARCHAR(191) DEFAULT NULL,
			issued_order_id BIGINT DEFAULT NULL,
			expires_at TIMESTAMPTZ DEFAULT NULL,
			created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
			updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
			CONSTRAINT uniq_ecom_gc_site_hash UNIQUE (site_id, code_hash)
		)');

		$this->addSql('CREATE TABLE IF NOT EXISTS ecommerce_store_credit_accounts (
			id BIGSERIAL PRIMARY KEY,
			site_id BIGINT NOT NULL,
			user_id BIGINT NOT NULL,
			currency_code VARCHAR(3) NOT NULL,
			balance_minor BIGINT NOT NULL DEFAULT 0 CHECK (balance_minor >= 0),
			updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
			CONSTRAINT uniq_ecom_sc_site_user_curr UNIQUE (site_id, user_id, currency_code)
		)');

		$this->addSql('CREATE TABLE IF NOT EXISTS ecommerce_credit_ledger (
			id BIGSERIAL PRIMARY KEY,
			site_id BIGINT NOT NULL,
			instrument_type VARCHAR(32) NOT NULL,
			instrument_id BIGINT NOT NULL,
			delta_minor BIGINT NOT NULL,
			balance_after_minor BIGINT NOT NULL CHECK (balance_after_minor >= 0),
			currency_code VARCHAR(3) NOT NULL,
			reason VARCHAR(64) NOT NULL,
			reference_type VARCHAR(64) DEFAULT NULL,
			reference_id BIGINT DEFAULT NULL,
			idempotency_key VARCHAR(128) NOT NULL,
			created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
			CONSTRAINT uniq_ecom_credit_ledger_idempotency UNIQUE (site_id, idempotency_key)
		)');

		$this->addSql('CREATE INDEX IF NOT EXISTS idx_ecom_credit_ledger_inst ON ecommerce_credit_ledger (site_id, instrument_type, instrument_id, created_at)');
	}

	#[\Override]
	public function down(Schema $schema): void
	{
		$this->addSql('DROP TABLE IF EXISTS ecommerce_credit_ledger');
		$this->addSql('DROP TABLE IF EXISTS ecommerce_store_credit_accounts');
		$this->addSql('DROP TABLE IF EXISTS ecommerce_gift_cards');
	}
}
