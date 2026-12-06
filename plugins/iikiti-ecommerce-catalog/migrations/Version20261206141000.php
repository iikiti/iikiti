<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCatalog\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;

final class Version20261206141000 extends AbstractMigration
{
	/** @var list<string> */
	private const PRODUCT_STI_COLUMNS = [
		'ecom_product_kind',
		'ecom_slug',
		'ecom_tax_category_code',
		'ecom_featured_asset_id',
		'ecom_min_price_minor',
		'ecom_max_price_minor',
		'ecom_base_currency',
	];

	public function getDescription(): string
	{
		return 'Add Product STI columns to objects (refreshing object_lookup view) and create iikiti-ecommerce-catalog tables.';
	}

	public function up(Schema $schema): void
	{
		$viewBuilder = new ObjectLookupViewBuilder();
		$schemaName = $viewBuilder->resolveSchemaName($this->connection);
		$qSchema = $this->connection->quoteSingleIdentifier($schemaName);

		$this->addSql(sprintf('ALTER TABLE %s.objects ADD COLUMN IF NOT EXISTS ecom_product_kind VARCHAR(32) DEFAULT NULL', $qSchema));
		$this->addSql(sprintf('ALTER TABLE %s.objects ADD COLUMN IF NOT EXISTS ecom_slug VARCHAR(191) DEFAULT NULL', $qSchema));
		$this->addSql(sprintf('ALTER TABLE %s.objects ADD COLUMN IF NOT EXISTS ecom_tax_category_code VARCHAR(64) DEFAULT NULL', $qSchema));
		$this->addSql(sprintf('ALTER TABLE %s.objects ADD COLUMN IF NOT EXISTS ecom_featured_asset_id BIGINT DEFAULT NULL', $qSchema));
		$this->addSql(sprintf('ALTER TABLE %s.objects ADD COLUMN IF NOT EXISTS ecom_min_price_minor BIGINT DEFAULT NULL', $qSchema));
		$this->addSql(sprintf('ALTER TABLE %s.objects ADD COLUMN IF NOT EXISTS ecom_max_price_minor BIGINT DEFAULT NULL', $qSchema));
		$this->addSql(sprintf('ALTER TABLE %s.objects ADD COLUMN IF NOT EXISTS ecom_base_currency VARCHAR(3) DEFAULT NULL', $qSchema));

		$columns = $viewBuilder->fetchObjectColumns($this->connection, $schemaName);
		foreach (self::PRODUCT_STI_COLUMNS as $col) {
			if (!in_array($col, $columns, true)) {
				$columns[] = $col;
			}
		}
		foreach ($viewBuilder->buildRefreshSql($this->connection, $schemaName, $columns) as $sql) {
			$this->addSql($sql);
		}

		$this->addSql(sprintf(<<<'SQL'
				CREATE TABLE IF NOT EXISTS %1$s.ecommerce_product_slug_registry (
					site_id BIGINT NOT NULL,
					slug VARCHAR(191) NOT NULL,
					product_id BIGINT NOT NULL REFERENCES %1$s.object_identity(id) ON DELETE CASCADE,
					PRIMARY KEY (site_id, slug)
				)
			SQL, $qSchema));

		$this->addSql(sprintf(<<<'SQL'
				CREATE TABLE IF NOT EXISTS %1$s.ecommerce_product_variants (
					id BIGSERIAL PRIMARY KEY,
					site_id BIGINT NOT NULL,
					product_id BIGINT NOT NULL REFERENCES %1$s.object_identity(id) ON DELETE CASCADE,
					sku VARCHAR(96) NOT NULL,
					title VARCHAR(255) NOT NULL DEFAULT '',
					is_default BOOLEAN NOT NULL DEFAULT FALSE,
					price_minor BIGINT NOT NULL DEFAULT 0,
					compare_at_price_minor BIGINT DEFAULT NULL,
					currency_code VARCHAR(3) NOT NULL DEFAULT 'USD',
					weight_grams INTEGER DEFAULT NULL,
					track_inventory BOOLEAN NOT NULL DEFAULT TRUE,
					allow_backorder BOOLEAN NOT NULL DEFAULT FALSE,
					tax_class_code VARCHAR(64) NOT NULL DEFAULT 'standard',
					enabled BOOLEAN NOT NULL DEFAULT TRUE,
					position INTEGER NOT NULL DEFAULT 0,
					CONSTRAINT uniq_ecom_variant_site_sku UNIQUE (site_id, sku)
				)
			SQL, $qSchema));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_variant_product ON %s.ecommerce_product_variants (site_id, product_id)', $qSchema));
	}

	public function down(Schema $schema): void
	{
		$viewBuilder = new ObjectLookupViewBuilder();
		$schemaName = $viewBuilder->resolveSchemaName($this->connection);
		$qSchema = $this->connection->quoteSingleIdentifier($schemaName);

		$this->addSql(sprintf('DROP TABLE IF EXISTS %s.ecommerce_product_variants', $qSchema));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s.ecommerce_product_slug_registry', $qSchema));

		foreach (self::PRODUCT_STI_COLUMNS as $col) {
			$this->addSql(sprintf('ALTER TABLE %s.objects DROP COLUMN IF EXISTS %s', $qSchema, $col));
		}

		$columns = array_values(array_diff($viewBuilder->fetchObjectColumns($this->connection, $schemaName), self::PRODUCT_STI_COLUMNS));
		foreach ($viewBuilder->buildRefreshSql($this->connection, $schemaName, $columns) as $sql) {
			$this->addSql($sql);
		}
	}
}
