<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCheckout\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;

final class Version20261216191000 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Add user_id FK index and partial unique default shipping/billing indexes on ecommerce_customer_addresses.';
	}

	public function up(Schema $schema): void
	{
		$qSchema = $this->connection->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($this->connection));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_addr_user_id ON %s.ecommerce_customer_addresses (user_id)', $qSchema));
		$this->addSql(sprintf('CREATE UNIQUE INDEX IF NOT EXISTS uniq_ecom_addr_default_shipping ON %s.ecommerce_customer_addresses (site_id, user_id) WHERE is_default_shipping = TRUE', $qSchema));
		$this->addSql(sprintf('CREATE UNIQUE INDEX IF NOT EXISTS uniq_ecom_addr_default_billing ON %s.ecommerce_customer_addresses (site_id, user_id) WHERE is_default_billing = TRUE', $qSchema));
	}

	public function down(Schema $schema): void
	{
		$qSchema = $this->connection->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($this->connection));
		$this->addSql(sprintf('DROP INDEX IF EXISTS %s.uniq_ecom_addr_default_billing', $qSchema));
		$this->addSql(sprintf('DROP INDEX IF EXISTS %s.uniq_ecom_addr_default_shipping', $qSchema));
		$this->addSql(sprintf('DROP INDEX IF EXISTS %s.idx_ecom_addr_user_id', $qSchema));
	}
}
