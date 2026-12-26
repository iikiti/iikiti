<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;

/**
 * Adds perceptual hashing columns (`asset_dhash`, `asset_phash`) to `objects`
 * with a partial index and refreshes `object_lookup`, and extends
 * `digital_asset_variants` with non-destructive edit metadata columns.
 */
final class Version20261226120000 extends AbstractMigration
{
	/** @var list<string> */
	private const NEW_OBJECT_COLUMNS = [
		'asset_dhash',
		'asset_phash',
	];

	public function getDescription(): string
	{
		return 'Add perceptual hash columns on objects (refresh object_lookup) and non-destructive edit columns on digital_asset_variants.';
	}

	public function up(Schema $schema): void
	{
		$viewBuilder = new ObjectLookupViewBuilder();
		$schemaName = $viewBuilder->resolveSchemaName($this->connection);

		$objects = $this->qualifiedTable($schemaName, 'objects');
		$identity = $this->qualifiedTable($schemaName, 'object_identity');
		$variants = $this->qualifiedTable($schemaName, 'digital_asset_variants');

		$this->addSql(sprintf(
			'ALTER TABLE %s ADD COLUMN IF NOT EXISTS asset_dhash VARCHAR(16) DEFAULT NULL, ADD COLUMN IF NOT EXISTS asset_phash VARCHAR(16) DEFAULT NULL',
			$objects,
		));

		$this->addSql(sprintf(
			'CREATE INDEX IF NOT EXISTS idx_objects_asset_perceptual_hashes ON %s (asset_dhash, asset_phash) WHERE asset_dhash IS NOT NULL OR asset_phash IS NOT NULL',
			$objects,
		));

		$columns = $viewBuilder->fetchObjectColumns($this->connection, $schemaName);
		if ([] !== $columns) {
			foreach (self::NEW_OBJECT_COLUMNS as $column) {
				if (!in_array($column, $columns, true)) {
					$columns[] = $column;
				}
			}
			foreach ($viewBuilder->buildRefreshSql($this->connection, $schemaName, $columns) as $statement) {
				$this->addSql($statement);
			}
		}

		$this->addSql(sprintf(
			'ALTER TABLE %s ADD COLUMN IF NOT EXISTS is_custom_edit BOOLEAN DEFAULT false NOT NULL, ADD COLUMN IF NOT EXISTS edit_label VARCHAR(120) DEFAULT NULL, ADD COLUMN IF NOT EXISTS edit_recipe JSONB DEFAULT NULL, ADD COLUMN IF NOT EXISTS source_version INT DEFAULT NULL, ADD COLUMN IF NOT EXISTS created_by_id BIGINT DEFAULT NULL, ADD COLUMN IF NOT EXISTS updated_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL',
			$variants,
		));

		$this->addSql(sprintf(
			'CREATE INDEX IF NOT EXISTS idx_digital_asset_variants_custom_edit ON %s (asset_id, is_custom_edit) WHERE is_custom_edit = true',
			$variants,
		));

		$this->addSql(sprintf(
			'CREATE INDEX IF NOT EXISTS idx_digital_asset_variants_created_by ON %s (created_by_id) WHERE created_by_id IS NOT NULL',
			$variants,
		));

		$this->addSql(sprintf(
			'ALTER TABLE %s ADD CONSTRAINT fk_digital_asset_variants_created_by FOREIGN KEY (created_by_id) REFERENCES %s (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE',
			$variants,
			$identity,
		));
	}

	public function down(Schema $schema): void
	{
		$viewBuilder = new ObjectLookupViewBuilder();
		$schemaName = $viewBuilder->resolveSchemaName($this->connection);

		$objects = $this->qualifiedTable($schemaName, 'objects');
		$lookup = $this->qualifiedTable($schemaName, 'object_lookup');
		$variants = $this->qualifiedTable($schemaName, 'digital_asset_variants');

		$this->addSql(sprintf('ALTER TABLE %s DROP CONSTRAINT IF EXISTS fk_digital_asset_variants_created_by', $variants));
		$this->addSql(sprintf('DROP INDEX IF EXISTS %s', $this->qualifiedTable($schemaName, 'idx_digital_asset_variants_created_by')));
		$this->addSql(sprintf('DROP INDEX IF EXISTS %s', $this->qualifiedTable($schemaName, 'idx_digital_asset_variants_custom_edit')));
		$this->addSql(sprintf(
			'ALTER TABLE %s DROP COLUMN IF EXISTS is_custom_edit, DROP COLUMN IF EXISTS edit_label, DROP COLUMN IF EXISTS edit_recipe, DROP COLUMN IF EXISTS source_version, DROP COLUMN IF EXISTS created_by_id, DROP COLUMN IF EXISTS updated_at',
			$variants,
		));

		$existingColumns = $viewBuilder->fetchObjectColumns($this->connection, $schemaName);
		$remainingColumns = array_values(array_diff($existingColumns, self::NEW_OBJECT_COLUMNS));

		if ([] !== $remainingColumns) {
			$this->addSql(sprintf('DROP TRIGGER IF EXISTS object_lookup_insert ON %s', $lookup));
			$this->addSql(sprintf('DROP TRIGGER IF EXISTS object_lookup_update ON %s', $lookup));
			$this->addSql(sprintf('DROP TRIGGER IF EXISTS object_lookup_delete ON %s', $lookup));
			$this->addSql(sprintf('DROP VIEW IF EXISTS %s', $lookup));
		}

		$this->addSql(sprintf('DROP INDEX IF EXISTS %s', $this->qualifiedTable($schemaName, 'idx_objects_asset_perceptual_hashes')));
		$this->addSql(sprintf(
			'ALTER TABLE %s DROP COLUMN IF EXISTS asset_dhash, DROP COLUMN IF EXISTS asset_phash',
			$objects,
		));

		if ([] !== $remainingColumns) {
			foreach ($viewBuilder->buildCreateSql($this->connection, $schemaName, $remainingColumns, replaceFunctions: true) as $statement) {
				$this->addSql($statement);
			}
		}
	}

	private function qualifiedTable(string $schemaName, string $tableName): string
	{
		return sprintf('"%s"."%s"', str_replace('"', '""', $schemaName), str_replace('"', '""', $tableName));
	}
}
