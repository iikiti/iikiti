<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCheckout\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261226010200 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Add order_id and variant_id indexes on ecommerce_order_items for co-purchase rollup performance.';
	}

	public function up(Schema $schema): void
	{
		$table = $this->table('ecommerce_order_items');
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_order_items_order_id ON %s (order_id)', $table));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_order_items_variant_id ON %s (variant_id)', $table));
	}

	public function down(Schema $schema): void
	{
		$this->addSql(sprintf('DROP INDEX IF EXISTS %s', $this->table('idx_ecom_order_items_variant_id')));
		$this->addSql(sprintf('DROP INDEX IF EXISTS %s', $this->table('idx_ecom_order_items_order_id')));
	}

	private function table(string $name): string
	{
		$quotedName = $this->connection->quoteSingleIdentifier($name);
		$schema = $_ENV['DB_SCHEMA'] ?? $_SERVER['DB_SCHEMA'] ?? getenv('DB_SCHEMA');
		if (!is_string($schema) || '' === trim($schema)) {
			return $quotedName;
		}
		$trimmedSchema = trim($schema);
		if (1 !== preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $trimmedSchema)) {
			throw new \InvalidArgumentException(sprintf('Invalid DB_SCHEMA identifier "%s".', $trimmedSchema));
		}

		return $this->connection->quoteSingleIdentifier($trimmedSchema).'.'.$quotedName;
	}
}
