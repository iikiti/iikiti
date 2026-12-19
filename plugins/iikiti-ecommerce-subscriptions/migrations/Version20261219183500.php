<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceSubscriptions\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;

final class Version20261219183500 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Add external_customer_id column and partial index to ecommerce_subscriptions for gateway card-updater customer binding.';
	}

	public function up(Schema $schema): void
	{
		$qSchema = $this->connection->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($this->connection));
		$this->addSql(sprintf('ALTER TABLE %s.ecommerce_subscriptions ADD COLUMN IF NOT EXISTS external_customer_id VARCHAR(191) DEFAULT NULL', $qSchema));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_sub_gateway_customer ON %s.ecommerce_subscriptions (site_id, gateway_code, external_customer_id) WHERE external_customer_id IS NOT NULL', $qSchema));
	}

	public function down(Schema $schema): void
	{
		$qSchema = $this->connection->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($this->connection));
		$this->addSql(sprintf('DROP INDEX IF EXISTS %s.idx_ecom_sub_gateway_customer', $qSchema));
		$this->addSql(sprintf('ALTER TABLE %s.ecommerce_subscriptions DROP COLUMN IF EXISTS external_customer_id', $qSchema));
	}
}
