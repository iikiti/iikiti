<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceSubscriptions\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;

final class Version20261219184500 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Add merchant_reference column and unique partial index to ecommerce_subscription_card_update_tokens for Adyen async webhook correlation.';
	}

	public function up(Schema $schema): void
	{
		$qSchema = $this->connection->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($this->connection));
		$this->addSql(sprintf('ALTER TABLE %s.ecommerce_subscription_card_update_tokens ADD COLUMN IF NOT EXISTS merchant_reference VARCHAR(191) DEFAULT NULL', $qSchema));
		$this->addSql(sprintf('CREATE UNIQUE INDEX IF NOT EXISTS uniq_ecom_sub_card_tok_merchant_ref ON %s.ecommerce_subscription_card_update_tokens (site_id, merchant_reference) WHERE merchant_reference IS NOT NULL', $qSchema));
	}

	public function down(Schema $schema): void
	{
		$qSchema = $this->connection->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($this->connection));
		$this->addSql(sprintf('DROP INDEX IF EXISTS %s.uniq_ecom_sub_card_tok_merchant_ref', $qSchema));
		$this->addSql(sprintf('ALTER TABLE %s.ecommerce_subscription_card_update_tokens DROP COLUMN IF EXISTS merchant_reference', $qSchema));
	}
}
