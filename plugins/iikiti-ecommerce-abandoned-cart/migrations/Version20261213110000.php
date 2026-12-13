<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceAbandonedCart\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261213110000 extends AbstractMigration
{
	#[\Override]
	public function getDescription(): string
	{
		return 'Create ecommerce_abandoned_cart_sequences and ecommerce_abandoned_cart_recoveries tables.';
	}

	#[\Override]
	public function up(Schema $schema): void
	{
		$this->addSql('CREATE TABLE IF NOT EXISTS ecommerce_abandoned_cart_sequences (
			id BIGSERIAL PRIMARY KEY,
			site_id BIGINT NOT NULL,
			step_number SMALLINT NOT NULL,
			delay_minutes INT NOT NULL DEFAULT 60,
			sender_key VARCHAR(64) NOT NULL DEFAULT \'ecommerce.abandoned_cart.reminder\',
			subject_override VARCHAR(191) DEFAULT NULL,
			coupon_promotion_id BIGINT DEFAULT NULL,
			coupon_expiry_hours INT DEFAULT NULL,
			enabled BOOLEAN NOT NULL DEFAULT TRUE,
			updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
			CONSTRAINT uniq_ecom_ac_seq_site_step UNIQUE (site_id, step_number)
		)');

		$this->addSql('CREATE TABLE IF NOT EXISTS ecommerce_abandoned_cart_recoveries (
			id BIGSERIAL PRIMARY KEY,
			site_id BIGINT NOT NULL,
			cart_id BIGINT NOT NULL,
			user_id BIGINT DEFAULT NULL,
			customer_email VARCHAR(191) NOT NULL,
			email_hash VARCHAR(64) NOT NULL,
			recovery_token_hash VARCHAR(64) NOT NULL,
			unsubscribe_token_hash VARCHAR(64) NOT NULL,
			status VARCHAR(32) NOT NULL DEFAULT \'pending\',
			last_step_sent SMALLINT NOT NULL DEFAULT 0,
			consent_granted BOOLEAN NOT NULL DEFAULT FALSE,
			consent_recorded_at TIMESTAMPTZ DEFAULT NULL,
			generated_coupon_code VARCHAR(64) DEFAULT NULL,
			recovered_order_id BIGINT DEFAULT NULL,
			next_send_at TIMESTAMPTZ DEFAULT NULL,
			created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
			updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
			CONSTRAINT uniq_ecom_ac_rec_site_cart UNIQUE (site_id, cart_id),
			CONSTRAINT uniq_ecom_ac_rec_token UNIQUE (recovery_token_hash),
			CONSTRAINT uniq_ecom_ac_unsub_token UNIQUE (unsubscribe_token_hash)
		)');

		$this->addSql('CREATE INDEX IF NOT EXISTS idx_ecom_ac_due ON ecommerce_abandoned_cart_recoveries (status, next_send_at)');
		$this->addSql('CREATE INDEX IF NOT EXISTS idx_ecom_ac_site_email ON ecommerce_abandoned_cart_recoveries (site_id, email_hash)');
	}

	#[\Override]
	public function down(Schema $schema): void
	{
		$this->addSql('DROP TABLE IF EXISTS ecommerce_abandoned_cart_recoveries');
		$this->addSql('DROP TABLE IF EXISTS ecommerce_abandoned_cart_sequences');
	}
}
