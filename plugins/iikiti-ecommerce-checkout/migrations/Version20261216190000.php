<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCheckout\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;

final class Version20261216190000 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Create ecommerce_customer_addresses table for saved customer shipping and billing addresses.';
	}

	public function up(Schema $schema): void
	{
		$qSchema = $this->connection->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($this->connection));

		$this->addSql(sprintf(<<<'SQL'
				CREATE TABLE IF NOT EXISTS %1$s.ecommerce_customer_addresses (
					id BIGSERIAL PRIMARY KEY,
					site_id BIGINT NOT NULL,
					user_id BIGINT NOT NULL REFERENCES %1$s.object_identity(id) ON DELETE CASCADE,
					label VARCHAR(64) DEFAULT NULL,
					recipient_name VARCHAR(191) NOT NULL,
					company VARCHAR(191) DEFAULT NULL,
					line1 VARCHAR(191) NOT NULL,
					line2 VARCHAR(191) DEFAULT NULL,
					city VARCHAR(128) NOT NULL,
					region VARCHAR(128) DEFAULT NULL,
					postal_code VARCHAR(32) NOT NULL,
					country_code CHAR(2) NOT NULL,
					phone VARCHAR(32) DEFAULT NULL,
					is_default_shipping BOOLEAN NOT NULL DEFAULT FALSE,
					is_default_billing BOOLEAN NOT NULL DEFAULT FALSE,
					created_at TIMESTAMP(0) NOT NULL,
					updated_at TIMESTAMP(0) NOT NULL
				)
			SQL, $qSchema));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_addr_site_user ON %s.ecommerce_customer_addresses (site_id, user_id)', $qSchema));
	}

	public function down(Schema $schema): void
	{
		$qSchema = $this->connection->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($this->connection));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s.ecommerce_customer_addresses', $qSchema));
	}
}
