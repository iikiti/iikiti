<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCore\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261206152000 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Add price_list_resolution_strategy and allow_coupon_stack_with_price_lists to ecommerce_store_settings.';
	}

	public function up(Schema $schema): void
	{
		$this->addSql("ALTER TABLE ecommerce_store_settings ADD COLUMN IF NOT EXISTS price_list_resolution_strategy VARCHAR(32) NOT NULL DEFAULT 'lowest'");
		$this->addSql('ALTER TABLE ecommerce_store_settings ADD COLUMN IF NOT EXISTS allow_coupon_stack_with_price_lists BOOLEAN DEFAULT NULL');
	}

	public function down(Schema $schema): void
	{
		$this->addSql('ALTER TABLE ecommerce_store_settings DROP COLUMN IF EXISTS allow_coupon_stack_with_price_lists');
		$this->addSql('ALTER TABLE ecommerce_store_settings DROP COLUMN IF EXISTS price_list_resolution_strategy');
	}
}
