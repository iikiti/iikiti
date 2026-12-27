<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;

/**
 * Adds stable cross-environment `uuid` column to `object_identity` (identity-only,
 * never added to partitioned `objects`), backfills existing rows in batches of 10k,
 * enforces NOT NULL via NOT VALID + VALIDATE CHECK, and refreshes `object_lookup`.
 *
 * The unique index is created concurrently in Version20261227120100.
 */
final class Version20261227120000 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Add object_identity.uuid column with batched backfill, NOT NULL constraint, and refreshed object_lookup view/triggers.';
	}

	public function up(Schema $schema): void
	{
		$viewBuilder = new ObjectLookupViewBuilder();
		$schemaName = $viewBuilder->resolveSchemaName($this->connection);
		$identity = $this->qualifiedTable($schemaName, 'object_identity');
		$checkName = 'chk_object_identity_uuid_not_null';

		// Add nullable column with no volatile default to avoid rewriting object_identity.
		$this->addSql(sprintf('ALTER TABLE %s ADD COLUMN IF NOT EXISTS uuid UUID DEFAULT NULL', $identity));

		// Temporarily disable iikiti_identity_requires_row around the uuid-only backfill:
		// uuid is identity-only (not on objects), so updating it cannot break consistency,
		// and disabling avoids pending deferred trigger events before ALTER TABLE and avoids
		// failing on pre-existing orphan identity rows.
		$this->addSql(sprintf(
			<<<'SQL'
				DO $$
				DECLARE
					has_trigger BOOLEAN;
				BEGIN
					SELECT EXISTS (
						SELECT 1
						FROM pg_trigger t
						JOIN pg_class c ON c.oid = t.tgrelid
						JOIN pg_namespace n ON n.oid = c.relnamespace
						WHERE n.nspname = %s
						  AND c.relname = 'object_identity'
						  AND t.tgname = 'iikiti_identity_requires_row'
						  AND NOT t.tgisinternal
					) INTO has_trigger;

					IF has_trigger THEN
						EXECUTE 'ALTER TABLE %s DISABLE TRIGGER iikiti_identity_requires_row';
					END IF;

					LOOP
						UPDATE %s
						SET uuid = gen_random_uuid()
						WHERE id IN (
							SELECT id FROM %s WHERE uuid IS NULL LIMIT 10000
						);
						EXIT WHEN NOT FOUND;
					END LOOP;

					IF has_trigger THEN
						EXECUTE 'ALTER TABLE %s ENABLE TRIGGER iikiti_identity_requires_row';
					END IF;
				END $$;
				SQL,
			$this->connection->quote($schemaName),
			$identity,
			$identity,
			$identity,
			$identity,
		));

		// Enforce NOT NULL without holding a full table scan lock during ADD CONSTRAINT.
		$this->addSql(sprintf('ALTER TABLE %s ADD CONSTRAINT %s CHECK (uuid IS NOT NULL) NOT VALID', $identity, $checkName));
		$this->addSql(sprintf('ALTER TABLE %s VALIDATE CONSTRAINT %s', $identity, $checkName));
		$this->addSql(sprintf('ALTER TABLE %s ALTER COLUMN uuid SET NOT NULL', $identity));
		$this->addSql(sprintf('ALTER TABLE %s DROP CONSTRAINT IF EXISTS %s', $identity, $checkName));

		$columns = $viewBuilder->fetchObjectColumns($this->connection, $schemaName);
		if ([] !== $columns) {
			foreach ($viewBuilder->buildRefreshSql($this->connection, $schemaName, $columns, ObjectLookupViewBuilder::IDENTITY_COLUMNS, ObjectLookupViewBuilder::IDENTITY_ONLY_COLUMNS) as $statement) {
				$this->addSql($statement);
			}
		}
	}

	public function down(Schema $schema): void
	{
		$viewBuilder = new ObjectLookupViewBuilder();
		$schemaName = $viewBuilder->resolveSchemaName($this->connection);
		$identity = $this->qualifiedTable($schemaName, 'object_identity');

		$columns = $viewBuilder->fetchObjectColumns($this->connection, $schemaName);
		if ([] !== $columns) {
			foreach ($viewBuilder->buildRefreshSql($this->connection, $schemaName, $columns, ObjectLookupViewBuilder::IDENTITY_COLUMNS, []) as $statement) {
				$this->addSql($statement);
			}
		}

		$this->addSql(sprintf('ALTER TABLE %s DROP COLUMN IF EXISTS uuid', $identity));
	}

	private function qualifiedTable(string $schemaName, string $tableName): string
	{
		return $this->connection->quoteSingleIdentifier($schemaName).'.'.$this->connection->quoteSingleIdentifier($tableName);
	}
}
