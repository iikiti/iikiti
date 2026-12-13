<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;

/**
 * Adds nullable api_token_hash on `objects`, adds a non-unique physical index,
 * refreshes `object_lookup`, and hashes existing plaintext ApiToken rows.
 */
final class Version20261213000000 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Add api_token_hash column on objects, refresh object_lookup view, and hash existing ApiToken values.';
	}

	public function up(Schema $schema): void
	{
		if (!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
			throw new \RuntimeException('ApiToken hash migration requires PostgreSQL.');
		}

		$viewBuilder = new ObjectLookupViewBuilder();
		$schemaName = $viewBuilder->resolveSchemaName($this->connection);
		$objects = $this->qualifiedTable($schemaName, 'objects');
		$objectLookup = $this->qualifiedTable($schemaName, 'object_lookup');

		$this->addSql(sprintf(
			'ALTER TABLE %s ADD COLUMN IF NOT EXISTS api_token_hash VARCHAR(64) DEFAULT NULL',
			$objects,
		));

		$this->addSql(sprintf(
			'CREATE INDEX IF NOT EXISTS idx_objects_api_token_hash ON %s (api_token_hash) WHERE api_token_hash IS NOT NULL',
			$objects,
		));

		$columns = $viewBuilder->fetchObjectColumns($this->connection, $schemaName);
		if ([] !== $columns) {
			if (!in_array('api_token_hash', $columns, true)) {
				$columns[] = 'api_token_hash';
			}
			foreach ($viewBuilder->buildRefreshSql($this->connection, $schemaName, $columns) as $statement) {
				$this->addSql($statement);
			}
		}

		// Update through object_lookup after view refresh so the INSTEAD OF UPDATE
		// trigger keeps object_identity synchronized.
		$this->addSql(sprintf(
			"UPDATE %s SET api_token_hash = encode(sha256(convert_to(token, 'UTF8')), 'hex'), token = NULL WHERE type IN ('apitoken', 'api_token') AND token IS NOT NULL AND api_token_hash IS NULL",
			$objectLookup,
		));
	}

	public function down(Schema $schema): void
	{
		if (!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
			throw new \RuntimeException('ApiToken hash migration requires PostgreSQL.');
		}

		$viewBuilder = new ObjectLookupViewBuilder();
		$schemaName = $viewBuilder->resolveSchemaName($this->connection);
		$objects = $this->qualifiedTable($schemaName, 'objects');

		$this->addSql(sprintf('DROP INDEX IF EXISTS %s.idx_objects_api_token_hash', $this->quoteIdentifier($schemaName)));

		$columns = array_values(array_diff(
			$viewBuilder->fetchObjectColumns($this->connection, $schemaName),
			['api_token_hash'],
		));
		if ([] !== $columns) {
			foreach ($viewBuilder->buildRefreshSql($this->connection, $schemaName, $columns) as $statement) {
				$this->addSql($statement);
			}
		}

		$this->addSql(sprintf('ALTER TABLE %s DROP COLUMN IF EXISTS api_token_hash', $objects));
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
