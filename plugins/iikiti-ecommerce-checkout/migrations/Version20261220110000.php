<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCheckout\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;

final class Version20261220110000 extends AbstractMigration
{
	#[\Override]
	public function getDescription(): string
	{
		return 'Add VAT reverse-charge and live tax provider correlation columns to ecommerce_carts and ecommerce_orders.';
	}

	#[\Override]
	public function up(Schema $schema): void
	{
		$qSchema = $this->connection->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($this->connection));

		$this->addSql(sprintf('ALTER TABLE %s.ecommerce_carts ADD COLUMN IF NOT EXISTS customer_vat_id VARCHAR(32) DEFAULT NULL', $qSchema));
		$this->addSql(sprintf('ALTER TABLE %s.ecommerce_carts ADD COLUMN IF NOT EXISTS vat_reverse_charge BOOLEAN NOT NULL DEFAULT FALSE', $qSchema));

		$this->addSql(sprintf('ALTER TABLE %s.ecommerce_orders ADD COLUMN IF NOT EXISTS customer_vat_id VARCHAR(32) DEFAULT NULL', $qSchema));
		$this->addSql(sprintf('ALTER TABLE %s.ecommerce_orders ADD COLUMN IF NOT EXISTS vat_reverse_charge BOOLEAN NOT NULL DEFAULT FALSE', $qSchema));
		$this->addSql(sprintf('ALTER TABLE %s.ecommerce_orders ADD COLUMN IF NOT EXISTS tax_calculation_ref VARCHAR(191) DEFAULT NULL', $qSchema));
		$this->addSql(sprintf('ALTER TABLE %s.ecommerce_orders ADD COLUMN IF NOT EXISTS tax_provider_code VARCHAR(64) DEFAULT NULL', $qSchema));
	}

	#[\Override]
	public function down(Schema $schema): void
	{
		$qSchema = $this->connection->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($this->connection));

		$this->addSql(sprintf('ALTER TABLE %s.ecommerce_carts DROP COLUMN IF EXISTS customer_vat_id', $qSchema));
		$this->addSql(sprintf('ALTER TABLE %s.ecommerce_carts DROP COLUMN IF EXISTS vat_reverse_charge', $qSchema));

		$this->addSql(sprintf('ALTER TABLE %s.ecommerce_orders DROP COLUMN IF EXISTS customer_vat_id', $qSchema));
		$this->addSql(sprintf('ALTER TABLE %s.ecommerce_orders DROP COLUMN IF EXISTS vat_reverse_charge', $qSchema));
		$this->addSql(sprintf('ALTER TABLE %s.ecommerce_orders DROP COLUMN IF EXISTS tax_calculation_ref', $qSchema));
		$this->addSql(sprintf('ALTER TABLE %s.ecommerce_orders DROP COLUMN IF EXISTS tax_provider_code', $qSchema));
	}
}
