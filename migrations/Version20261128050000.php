<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;

/**
 * Adds the nullable `api_token_auth_proofs` column on `objects` for RFC 8176
 * authentication proofs persisted on `ApiToken` and refreshes `object_lookup`.
 */
final class Version20261128050000 extends AbstractMigration
{
	/** @var list<string> */
	private const NEW_OBJECT_COLUMNS = [
		'api_token_auth_proofs',
	];

	public function getDescription(): string
	{
		return 'Add api_token_auth_proofs JSON column on objects and refresh object_lookup view.';
	}

	public function up(Schema $schema): void
	{
		$viewBuilder = new ObjectLookupViewBuilder();
		$schemaName = $viewBuilder->resolveSchemaName($this->connection);
		$objects = $this->qualifiedTable($schemaName, 'objects');

		$this->addSql(sprintf(
			'ALTER TABLE %s ADD COLUMN IF NOT EXISTS api_token_auth_proofs JSON DEFAULT NULL',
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
		$viewBuilder = new ObjectLookupViewBuilder();
		$schemaName = $viewBuilder->resolveSchemaName($this->connection);
		$objects = $this->qualifiedTable($schemaName, 'objects');
		$lookup = $this->qualifiedTable($schemaName, 'object_lookup');

		$existingColumns = $viewBuilder->fetchObjectColumns($this->connection, $schemaName);
		$remainingColumns = array_values(array_diff($existingColumns, self::NEW_OBJECT_COLUMNS));

		if ([] !== $remainingColumns) {
			$this->addSql(sprintf('DROP TRIGGER IF EXISTS object_lookup_insert ON %s', $lookup));
			$this->addSql(sprintf('DROP TRIGGER IF EXISTS object_lookup_update ON %s', $lookup));
			$this->addSql(sprintf('DROP TRIGGER IF EXISTS object_lookup_delete ON %s', $lookup));
			$this->addSql(sprintf('DROP VIEW IF EXISTS %s', $lookup));
		}

		$this->addSql(sprintf(
			'ALTER TABLE %s DROP COLUMN IF EXISTS api_token_auth_proofs',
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
		return $this->connection->quoteSingleIdentifier($schemaName).'.'.$this->connection->quoteSingleIdentifier($tableName);
	}
}
