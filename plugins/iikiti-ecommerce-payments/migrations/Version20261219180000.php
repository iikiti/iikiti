<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommercePayments\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;

final class Version20261219180000 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Add redacted summary_json column to ecommerce_payment_webhook_events for downstream subscription dunning listeners.';
	}

	public function up(Schema $schema): void
	{
		$qSchema = $this->connection->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($this->connection));
		$this->addSql(sprintf('ALTER TABLE %s.ecommerce_payment_webhook_events ADD COLUMN IF NOT EXISTS summary_json JSONB DEFAULT NULL', $qSchema));
	}

	public function down(Schema $schema): void
	{
		$qSchema = $this->connection->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($this->connection));
		$this->addSql(sprintf('ALTER TABLE %s.ecommerce_payment_webhook_events DROP COLUMN IF EXISTS summary_json', $qSchema));
	}
}
