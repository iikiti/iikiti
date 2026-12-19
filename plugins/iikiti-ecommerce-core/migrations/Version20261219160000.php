<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCore\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261219160000 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Add store_timezone, closed_behavior, closed_message, and store_hours_json to ecommerce_store_settings.';
	}

	public function up(Schema $schema): void
	{
		$this->addSql("ALTER TABLE ecommerce_store_settings ADD COLUMN IF NOT EXISTS store_timezone VARCHAR(64) NOT NULL DEFAULT 'UTC'");
		$this->addSql("ALTER TABLE ecommerce_store_settings ADD COLUMN IF NOT EXISTS closed_behavior VARCHAR(32) NOT NULL DEFAULT 'notice_only'");
		$this->addSql('ALTER TABLE ecommerce_store_settings ADD COLUMN IF NOT EXISTS closed_message TEXT DEFAULT NULL');
		$this->addSql('ALTER TABLE ecommerce_store_settings ADD COLUMN IF NOT EXISTS store_hours_json JSONB DEFAULT NULL');
	}

	public function down(Schema $schema): void
	{
		$this->addSql('ALTER TABLE ecommerce_store_settings DROP COLUMN IF EXISTS store_hours_json');
		$this->addSql('ALTER TABLE ecommerce_store_settings DROP COLUMN IF EXISTS closed_message');
		$this->addSql('ALTER TABLE ecommerce_store_settings DROP COLUMN IF EXISTS closed_behavior');
		$this->addSql('ALTER TABLE ecommerce_store_settings DROP COLUMN IF EXISTS store_timezone');
	}
}
