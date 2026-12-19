<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommercePayments\Migrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;

final class Version20261219201000 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Make ecommerce_payment_transactions.order_id nullable and add source_type/source_reference for non-cart direct payments (e.g. forms).';
	}

	public function up(Schema $schema): void
	{
		if (!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
			throw new \RuntimeException('iikiti-ecommerce-payments migration requires PostgreSQL.');
		}

		$s = new ObjectLookupViewBuilder()->resolveSchemaName($this->connection);
		$q = static fn (string $t): string => '' !== $s ? $s.'.'.$t : $t;
		$txTable = $q('ecommerce_payment_transactions');

		$this->addSql(sprintf('ALTER TABLE %s ALTER COLUMN order_id DROP NOT NULL', $txTable));
		$this->addSql(sprintf("ALTER TABLE %s ADD COLUMN IF NOT EXISTS source_type VARCHAR(32) NOT NULL DEFAULT 'order'", $txTable));
		$this->addSql(sprintf('ALTER TABLE %s ADD COLUMN IF NOT EXISTS source_reference VARCHAR(128) DEFAULT NULL', $txTable));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_payment_source ON %s (site_id, source_type, source_reference)', $txTable));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_payment_gateway_ref ON %s (site_id, gateway_code, gateway_reference)', $txTable));
	}

	public function down(Schema $schema): void
	{
		$s = new ObjectLookupViewBuilder()->resolveSchemaName($this->connection);
		$q = static fn (string $t): string => '' !== $s ? $s.'.'.$t : $t;
		$txTable = $q('ecommerce_payment_transactions');

		$this->addSql(sprintf('DROP INDEX IF EXISTS %s', $q('idx_ecom_payment_gateway_ref')));
		$this->addSql(sprintf('DROP INDEX IF EXISTS %s', $q('idx_ecom_payment_source')));
		$this->addSql(sprintf('ALTER TABLE %s DROP COLUMN IF EXISTS source_reference', $txTable));
		$this->addSql(sprintf('ALTER TABLE %s DROP COLUMN IF EXISTS source_type', $txTable));
	}
}
