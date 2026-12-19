<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceInventory\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261219160500 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Add optional business_location_id column and index to ecommerce_warehouses.';
	}

	public function up(Schema $schema): void
	{
		$this->addSql('ALTER TABLE ecommerce_warehouses ADD COLUMN IF NOT EXISTS business_location_id BIGINT DEFAULT NULL');
		$this->addSql('CREATE INDEX IF NOT EXISTS idx_ecom_warehouses_site_biz_loc ON ecommerce_warehouses (site_id, business_location_id)');
	}

	public function down(Schema $schema): void
	{
		$this->addSql('DROP INDEX IF EXISTS idx_ecom_warehouses_site_biz_loc');
		$this->addSql('ALTER TABLE ecommerce_warehouses DROP COLUMN IF EXISTS business_location_id');
	}
}
