<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceBundles\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261226010300 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Create ecommerce_copurchase_pairs rollup table for frequently-bought-together recommendations.';
	}

	public function up(Schema $schema): void
	{
		$table = $this->table('ecommerce_copurchase_pairs');
		$this->addSql(sprintf(
			'CREATE TABLE IF NOT EXISTS %s ('.
			'site_id BIGINT NOT NULL, '.
			'product_id BIGINT NOT NULL, '.
			'related_product_id BIGINT NOT NULL, '.
			'customer_count INTEGER NOT NULL, '.
			'order_count INTEGER NOT NULL, '.
			'lift DOUBLE PRECISION NOT NULL DEFAULT 1.0, '.
			'score DOUBLE PRECISION NOT NULL DEFAULT 0.0, '.
			'computed_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL DEFAULT NOW(), '.
			'PRIMARY KEY (site_id, product_id, related_product_id)'.
			')',
			$table,
		));

		$this->addSql(sprintf(
			'CREATE INDEX IF NOT EXISTS idx_ecom_copurchase_lookup ON %s (site_id, product_id, score DESC)',
			$table,
		));
	}

	public function down(Schema $schema): void
	{
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s', $this->table('ecommerce_copurchase_pairs')));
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
