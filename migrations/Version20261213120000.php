<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261213120000 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Add composite reference lookup index on ecommerce_credit_ledger for order refund queries.';
	}

	public function up(Schema $schema): void
	{
		$this->addSql('CREATE INDEX IF NOT EXISTS idx_ecom_credit_ledger_ref ON ecommerce_credit_ledger (site_id, instrument_type, reference_type, reference_id)');
	}

	public function down(Schema $schema): void
	{
		$this->addSql('DROP INDEX IF EXISTS idx_ecom_credit_ledger_ref');
	}
}
