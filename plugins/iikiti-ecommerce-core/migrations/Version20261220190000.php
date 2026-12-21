<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCore\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261220190000 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Add guest price-hiding settings (hide_prices_from_guests, hide_add_to_cart_from_guests, guest_price_label) to ecommerce_store_settings.';
	}

	public function up(Schema $schema): void
	{
		$this->addSql('ALTER TABLE ecommerce_store_settings ADD COLUMN IF NOT EXISTS hide_prices_from_guests BOOLEAN NOT NULL DEFAULT FALSE');
		$this->addSql('ALTER TABLE ecommerce_store_settings ADD COLUMN IF NOT EXISTS hide_add_to_cart_from_guests BOOLEAN NOT NULL DEFAULT FALSE');
		$this->addSql('ALTER TABLE ecommerce_store_settings ADD COLUMN IF NOT EXISTS guest_price_label VARCHAR(120) DEFAULT NULL');
	}

	public function down(Schema $schema): void
	{
		$this->addSql('ALTER TABLE ecommerce_store_settings DROP COLUMN IF EXISTS guest_price_label');
		$this->addSql('ALTER TABLE ecommerce_store_settings DROP COLUMN IF EXISTS hide_add_to_cart_from_guests');
		$this->addSql('ALTER TABLE ecommerce_store_settings DROP COLUMN IF EXISTS hide_prices_from_guests');
	}
}
