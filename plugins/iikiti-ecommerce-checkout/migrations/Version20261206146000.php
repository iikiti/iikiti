<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCheckout\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;

final class Version20261206146000 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Create iikiti-ecommerce-checkout tables (orders, return requests, carts, tax, entitlements).';
	}

	public function up(Schema $schema): void
	{
		$qSchema = $this->connection->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($this->connection));

		$this->addSql(sprintf(<<<'SQL'
				CREATE TABLE IF NOT EXISTS %1$s.ecommerce_orders (
					id BIGSERIAL PRIMARY KEY,
					site_id BIGINT NOT NULL,
					user_id BIGINT DEFAULT NULL REFERENCES %1$s.object_identity(id) ON DELETE SET NULL,
					order_number VARCHAR(64) NOT NULL,
					state VARCHAR(32) NOT NULL DEFAULT 'draft',
					currency_code VARCHAR(3) NOT NULL,
					total_minor BIGINT NOT NULL,
					customer_email VARCHAR(191) NOT NULL,
					guest_access_token_hash VARCHAR(64) DEFAULT NULL,
					guest_access_token_expires_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
					created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
					CONSTRAINT uniq_ecom_order_site_number UNIQUE (site_id, order_number)
				)
			SQL, $qSchema));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_order_site_state ON %s.ecommerce_orders (site_id, state, created_at)', $qSchema));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_order_user ON %s.ecommerce_orders (site_id, user_id)', $qSchema));

		$this->addSql(sprintf(<<<'SQL'
				CREATE TABLE IF NOT EXISTS %1$s.ecommerce_return_requests (
					id BIGSERIAL PRIMARY KEY,
					site_id BIGINT NOT NULL,
					order_id BIGINT NOT NULL REFERENCES %1$s.ecommerce_orders(id) ON DELETE CASCADE,
					state VARCHAR(32) NOT NULL DEFAULT 'requested',
					reason TEXT NOT NULL,
					created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL
				)
			SQL, $qSchema));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_rma_order ON %s.ecommerce_return_requests (site_id, order_id)', $qSchema));
	}

	public function down(Schema $schema): void
	{
		$qSchema = $this->connection->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($this->connection));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s.ecommerce_return_requests', $qSchema));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s.ecommerce_orders', $qSchema));
	}
}
