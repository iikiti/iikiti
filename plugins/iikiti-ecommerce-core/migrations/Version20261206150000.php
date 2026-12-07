<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCore\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261206150000 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Add post-order self-service modification window settings to ecommerce_store_settings.';
	}

	public function up(Schema $schema): void
	{
		$this->addSql('ALTER TABLE ecommerce_store_settings ADD COLUMN IF NOT EXISTS order_modification_window_minutes INTEGER NOT NULL DEFAULT 30');
		$this->addSql('ALTER TABLE ecommerce_store_settings ADD COLUMN IF NOT EXISTS allow_order_address_change BOOLEAN NOT NULL DEFAULT TRUE');
		$this->addSql('ALTER TABLE ecommerce_store_settings ADD COLUMN IF NOT EXISTS allow_order_payment_change BOOLEAN NOT NULL DEFAULT TRUE');
		$this->addSql('ALTER TABLE ecommerce_store_settings ADD COLUMN IF NOT EXISTS allow_order_self_cancel BOOLEAN NOT NULL DEFAULT TRUE');
		$this->addSql('ALTER TABLE ecommerce_store_settings ADD COLUMN IF NOT EXISTS allow_digital_order_self_cancel BOOLEAN NOT NULL DEFAULT FALSE');
	}

	public function down(Schema $schema): void
	{
		$this->addSql('ALTER TABLE ecommerce_store_settings DROP COLUMN IF EXISTS allow_digital_order_self_cancel');
		$this->addSql('ALTER TABLE ecommerce_store_settings DROP COLUMN IF EXISTS allow_order_self_cancel');
		$this->addSql('ALTER TABLE ecommerce_store_settings DROP COLUMN IF EXISTS allow_order_payment_change');
		$this->addSql('ALTER TABLE ecommerce_store_settings DROP COLUMN IF EXISTS allow_order_address_change');
		$this->addSql('ALTER TABLE ecommerce_store_settings DROP COLUMN IF EXISTS order_modification_window_minutes');
	}
}
