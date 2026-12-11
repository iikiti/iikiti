<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;

/**
 * Adds TranslationJob STI columns on `objects`, partial indexes, and refreshes `object_lookup`.
 */
final class Version20261210000000 extends AbstractMigration
{
	/** @var list<string> */
	private const NEW_OBJECT_COLUMNS = [
		'translation_job_source_object_id',
		'translation_job_source_object_type',
		'translation_job_source_locale',
		'translation_job_target_locale',
		'translation_job_status',
		'translation_job_provider_key',
		'translation_job_requested_by_id',
		'translation_job_error',
		'translation_job_completed_at',
	];

	public function getDescription(): string
	{
		return 'Add TranslationJob STI columns on objects, partial indexes, and refresh object_lookup view.';
	}

	public function up(Schema $schema): void
	{
		if (!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
			throw new \RuntimeException('TranslationJob migration requires PostgreSQL.');
		}

		$viewBuilder = new ObjectLookupViewBuilder();
		$schemaName = $viewBuilder->resolveSchemaName($this->connection);
		$objects = $this->qualifiedTable($schemaName, 'objects');

		$this->addSql(sprintf(
			'ALTER TABLE %s '.
			'ADD COLUMN IF NOT EXISTS translation_job_source_object_id BIGINT DEFAULT NULL, '.
			'ADD COLUMN IF NOT EXISTS translation_job_source_object_type VARCHAR(64) DEFAULT NULL, '.
			'ADD COLUMN IF NOT EXISTS translation_job_source_locale VARCHAR(35) DEFAULT NULL, '.
			'ADD COLUMN IF NOT EXISTS translation_job_target_locale VARCHAR(35) DEFAULT NULL, '.
			'ADD COLUMN IF NOT EXISTS translation_job_status VARCHAR(32) DEFAULT NULL, '.
			'ADD COLUMN IF NOT EXISTS translation_job_provider_key VARCHAR(64) DEFAULT NULL, '.
			'ADD COLUMN IF NOT EXISTS translation_job_requested_by_id BIGINT DEFAULT NULL, '.
			'ADD COLUMN IF NOT EXISTS translation_job_error TEXT DEFAULT NULL, '.
			'ADD COLUMN IF NOT EXISTS translation_job_completed_at TIMESTAMPTZ DEFAULT NULL',
			$objects,
		));

		$this->addSql(sprintf(
			"CREATE INDEX IF NOT EXISTS idx_objects_translation_job_site_status ON %s (site_id, translation_job_status, created_date DESC) WHERE type = 'translationjob'",
			$objects,
		));
		$this->addSql(sprintf(
			"CREATE INDEX IF NOT EXISTS idx_objects_translation_job_open_lookup ON %s (site_id, translation_job_source_object_type, translation_job_source_object_id, translation_job_target_locale) WHERE type = 'translationjob' AND translation_job_status IN ('pending', 'in_progress')",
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
	}

	public function down(Schema $schema): void
	{
		if (!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
			throw new \RuntimeException('TranslationJob migration requires PostgreSQL.');
		}

		$viewBuilder = new ObjectLookupViewBuilder();
		$schemaName = $viewBuilder->resolveSchemaName($this->connection);
		$objects = $this->qualifiedTable($schemaName, 'objects');

		$this->addSql(sprintf('DROP INDEX IF EXISTS %s.idx_objects_translation_job_site_status', $this->quoteIdentifier($schemaName)));
		$this->addSql(sprintf('DROP INDEX IF EXISTS %s.idx_objects_translation_job_open_lookup', $this->quoteIdentifier($schemaName)));

		$columns = array_values(array_diff(
			$viewBuilder->fetchObjectColumns($this->connection, $schemaName),
			self::NEW_OBJECT_COLUMNS,
		));
		if ([] !== $columns) {
			foreach ($viewBuilder->buildRefreshSql($this->connection, $schemaName, $columns) as $statement) {
				$this->addSql($statement);
			}
		}

		$this->addSql(sprintf(
			'ALTER TABLE %s '.
			'DROP COLUMN IF EXISTS translation_job_source_object_id, '.
			'DROP COLUMN IF EXISTS translation_job_source_object_type, '.
			'DROP COLUMN IF EXISTS translation_job_source_locale, '.
			'DROP COLUMN IF EXISTS translation_job_target_locale, '.
			'DROP COLUMN IF EXISTS translation_job_status, '.
			'DROP COLUMN IF EXISTS translation_job_provider_key, '.
			'DROP COLUMN IF EXISTS translation_job_requested_by_id, '.
			'DROP COLUMN IF EXISTS translation_job_error, '.
			'DROP COLUMN IF EXISTS translation_job_completed_at',
			$objects,
		));
	}

	private function qualifiedTable(string $schemaName, string $table): string
	{
		return $this->quoteIdentifier($schemaName).'.'.$this->quoteIdentifier($table);
	}

	private function quoteIdentifier(string $identifier): string
	{
		return '"'.str_replace('"', '""', $identifier).'"';
	}
}
