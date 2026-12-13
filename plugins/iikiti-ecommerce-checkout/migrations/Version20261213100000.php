<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCheckout\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261213100000 extends AbstractMigration
{
	#[\Override]
	public function getDescription(): string
	{
		return 'Add customer_email and updated_at index to ecommerce_carts for abandoned cart recovery.';
	}

	#[\Override]
	public function up(Schema $schema): void
	{
		$this->addSql('DO $$ BEGIN IF EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema = current_schema() AND table_name = \'ecommerce_carts\') THEN ALTER TABLE ecommerce_carts ADD COLUMN IF NOT EXISTS customer_email VARCHAR(191) DEFAULT NULL; CREATE INDEX IF NOT EXISTS idx_ecom_cart_site_updated ON ecommerce_carts (site_id, updated_at); END IF; END $$;');
	}

	#[\Override]
	public function down(Schema $schema): void
	{
		$this->addSql('DROP INDEX IF EXISTS idx_ecom_cart_site_updated');
		$this->addSql('ALTER TABLE ecommerce_carts DROP COLUMN IF EXISTS customer_email');
	}
}
