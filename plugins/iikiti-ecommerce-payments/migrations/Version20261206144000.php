<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommercePayments\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;

final class Version20261206144000 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Create iikiti-ecommerce-payments tables (method configs, payment transactions, webhook events).';
	}

	public function up(Schema $schema): void
	{
		$qSchema = $this->connection->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($this->connection));

		$this->addSql(sprintf(<<<'SQL'
				CREATE TABLE IF NOT EXISTS %1$s.ecommerce_payment_method_configs (
					id BIGSERIAL PRIMARY KEY,
					site_id BIGINT NOT NULL,
					gateway_code VARCHAR(64) NOT NULL,
					display_name VARCHAR(191) NOT NULL,
					enabled BOOLEAN NOT NULL DEFAULT FALSE,
					capture_mode VARCHAR(32) NOT NULL DEFAULT 'automatic',
					updated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
					CONSTRAINT uniq_ecom_payment_method_site_code UNIQUE (site_id, gateway_code)
				)
			SQL, $qSchema));

		$this->addSql(sprintf(<<<'SQL'
				CREATE TABLE IF NOT EXISTS %1$s.ecommerce_payment_transactions (
					id BIGSERIAL PRIMARY KEY,
					site_id BIGINT NOT NULL,
					order_id BIGINT NOT NULL,
					gateway_code VARCHAR(64) NOT NULL,
					idempotency_key VARCHAR(128) NOT NULL,
					amount_minor BIGINT NOT NULL,
					refunded_minor BIGINT NOT NULL DEFAULT 0,
					currency_code VARCHAR(3) NOT NULL,
					state VARCHAR(32) NOT NULL DEFAULT 'pending',
					gateway_reference VARCHAR(191) DEFAULT NULL,
					created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
					CONSTRAINT uniq_ecom_payment_idempotency UNIQUE (site_id, idempotency_key)
				)
			SQL, $qSchema));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_payment_order ON %s.ecommerce_payment_transactions (site_id, order_id)', $qSchema));

		$this->addSql(sprintf(<<<'SQL'
				CREATE TABLE IF NOT EXISTS %1$s.ecommerce_payment_webhook_events (
					id BIGSERIAL PRIMARY KEY,
					site_id BIGINT NOT NULL,
					gateway_code VARCHAR(64) NOT NULL,
					external_event_id VARCHAR(191) NOT NULL,
					event_type VARCHAR(128) NOT NULL,
					status VARCHAR(32) NOT NULL DEFAULT 'received',
					received_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
					processed_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
					CONSTRAINT uniq_ecom_webhook_site_gateway_event UNIQUE (site_id, gateway_code, external_event_id)
				)
			SQL, $qSchema));
	}

	public function down(Schema $schema): void
	{
		$qSchema = $this->connection->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($this->connection));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s.ecommerce_payment_webhook_events', $qSchema));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s.ecommerce_payment_transactions', $qSchema));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s.ecommerce_payment_method_configs', $qSchema));
	}
}
