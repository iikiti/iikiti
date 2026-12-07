<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceShipping\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;

final class Version20261206160500 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Extend ecommerce_shipping_zones (states, postal prefixes, fallback) and ecommerce_shipping_methods (allowed_user_group_ids).';
	}

	public function up(Schema $schema): void
	{
		$qSchema = $this->connection->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($this->connection));

		$this->addSql(sprintf("ALTER TABLE %s.ecommerce_shipping_zones ADD COLUMN IF NOT EXISTS states_json JSONB NOT NULL DEFAULT '{}'::jsonb", $qSchema));
		$this->addSql(sprintf("ALTER TABLE %s.ecommerce_shipping_zones ADD COLUMN IF NOT EXISTS postal_prefixes_json JSONB NOT NULL DEFAULT '[]'::jsonb", $qSchema));
		$this->addSql(sprintf('ALTER TABLE %s.ecommerce_shipping_zones ADD COLUMN IF NOT EXISTS is_fallback BOOLEAN NOT NULL DEFAULT FALSE', $qSchema));

		$this->addSql(sprintf("ALTER TABLE %s.ecommerce_shipping_methods ADD COLUMN IF NOT EXISTS allowed_user_group_ids JSONB NOT NULL DEFAULT '[]'::jsonb", $qSchema));
	}

	public function down(Schema $schema): void
	{
		$qSchema = $this->connection->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($this->connection));

		$this->addSql(sprintf('ALTER TABLE %s.ecommerce_shipping_methods DROP COLUMN IF EXISTS allowed_user_group_ids', $qSchema));
		$this->addSql(sprintf('ALTER TABLE %s.ecommerce_shipping_zones DROP COLUMN IF EXISTS is_fallback', $qSchema));
		$this->addSql(sprintf('ALTER TABLE %s.ecommerce_shipping_zones DROP COLUMN IF EXISTS postal_prefixes_json', $qSchema));
		$this->addSql(sprintf('ALTER TABLE %s.ecommerce_shipping_zones DROP COLUMN IF EXISTS states_json', $qSchema));
	}
}
