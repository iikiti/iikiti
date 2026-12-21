<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCheckout\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;

final class Version20261220191000 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Add nullable paid_at column to ecommerce_orders to decouple payment settlement from fulfillment state.';
	}

	public function up(Schema $schema): void
	{
		$qSchema = $this->connection->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($this->connection));

		$this->addSql(sprintf('ALTER TABLE %s.ecommerce_orders ADD COLUMN IF NOT EXISTS paid_at TIMESTAMPTZ DEFAULT NULL', $qSchema));
	}

	public function down(Schema $schema): void
	{
		$qSchema = $this->connection->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($this->connection));

		$this->addSql(sprintf('ALTER TABLE %s.ecommerce_orders DROP COLUMN IF EXISTS paid_at', $qSchema));
	}
}
