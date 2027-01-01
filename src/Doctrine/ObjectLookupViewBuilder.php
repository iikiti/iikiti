<?php

declare(strict_types=1);

namespace iikiti\CMS\Doctrine;

use Doctrine\DBAL\Connection;

/**
 * Builds PostgreSQL DDL statements to create or refresh the `object_lookup` view
 * and its INSTEAD OF triggers whenever columns are added to or removed from `objects`.
 */
final class ObjectLookupViewBuilder
{
	/** @var list<string> */
	public const IDENTITY_COLUMNS = [
		'token',
		'slug',
		'asset_public_token',
		'icon_set_id',
		'icon_name',
		'api_token_user_id',
	];

	/**
	 * Columns that live exclusively on `object_identity` (not on the partitioned
	 * `objects` table), projected through `object_lookup` without rewriting every
	 * `objects` partition during backfill.
	 *
	 * @var list<string>
	 */
	public const IDENTITY_ONLY_COLUMNS = [
		'uuid',
	];

	private const IDENTIFIER_PATTERN = '/^[A-Za-z_][A-Za-z0-9_]*$/';

	/**
	 * Builds SQL statements to drop and recreate the `object_lookup` view along with
	 * `iikiti_object_lookup_insert`, `iikiti_object_lookup_update`, and
	 * `iikiti_object_lookup_delete` trigger functions and triggers.
	 *
	 * @param list<string>      $objectColumns
	 * @param list<string>      $identityColumns
	 * @param list<string>|null $identityOnlyColumns
	 *
	 * @return list<string>
	 */
	public function buildRefreshSql(
		Connection $connection,
		string $schemaName,
		array $objectColumns,
		array $identityColumns = self::IDENTITY_COLUMNS,
		?array $identityOnlyColumns = null,
	): array {
		$this->assertValidIdentifier($schemaName, 'schema');
		$resolvedIdentityOnly = $identityOnlyColumns ?? $this->resolveExistingIdentityOnlyColumns($connection, $schemaName);
		$lookup = $this->qualifiedName($connection, $schemaName, 'object_lookup');

		return [
			sprintf('DROP TRIGGER IF EXISTS object_lookup_insert ON %s', $lookup),
			sprintf('DROP TRIGGER IF EXISTS object_lookup_update ON %s', $lookup),
			sprintf('DROP TRIGGER IF EXISTS object_lookup_delete ON %s', $lookup),
			sprintf('DROP VIEW IF EXISTS %s', $lookup),
			...$this->buildCreateSql($connection, $schemaName, $objectColumns, $identityColumns, replaceFunctions: true, identityOnlyColumns: $resolvedIdentityOnly),
		];
	}

	/**
	 * Builds SQL statements to create the `object_lookup` view and its INSTEAD OF
	 * trigger functions and triggers, matching the partitioned schema layout.
	 *
	 * @param list<string> $objectColumns
	 * @param list<string> $identityColumns
	 * @param list<string> $identityOnlyColumns
	 *
	 * @return list<string>
	 */
	public function buildCreateSql(
		Connection $connection,
		string $schemaName,
		array $objectColumns,
		array $identityColumns = self::IDENTITY_COLUMNS,
		bool $replaceFunctions = false,
		array $identityOnlyColumns = self::IDENTITY_ONLY_COLUMNS,
	): array {
		$this->assertValidIdentifier($schemaName, 'schema');
		$this->assertValidColumns($objectColumns, $identityColumns, $identityOnlyColumns);

		$identity = $this->qualifiedName($connection, $schemaName, 'object_identity');
		$objects = $this->qualifiedName($connection, $schemaName, 'objects');
		$lookup = $this->qualifiedName($connection, $schemaName, 'object_lookup');

		$select = [];
		foreach ($objectColumns as $column) {
			$quoted = $this->quoteIdentifier($connection, $column);
			if ('id' === $column || in_array($column, $identityColumns, true)) {
				$select[] = sprintf('identity.%s AS %s', $quoted, $quoted);
			} else {
				$select[] = sprintf('row.%s AS %s', $quoted, $quoted);
			}
		}
		foreach ($identityOnlyColumns as $column) {
			$quoted = $this->quoteIdentifier($connection, $column);
			$select[] = sprintf('identity.%s AS %s', $quoted, $quoted);
		}

		$insertFunction = $this->qualifiedName($connection, $schemaName, 'iikiti_object_lookup_insert');
		$updateFunction = $this->qualifiedName($connection, $schemaName, 'iikiti_object_lookup_update');
		$deleteFunction = $this->qualifiedName($connection, $schemaName, 'iikiti_object_lookup_delete');

		$allIdentityColumns = ['site_id', 'created_date', ...$identityColumns];
		$insertIdentityColumns = [...$allIdentityColumns, ...$identityOnlyColumns];
		$identityValues = array_map(
			fn (string $column): string => 'uuid' === $column ?
				sprintf('COALESCE(NEW.%s, gen_random_uuid())', $this->quoteIdentifier($connection, $column)) :
				'NEW.'.$this->quoteIdentifier($connection, $column),
			$insertIdentityColumns,
		);
		$insertColumns = $this->quotedColumns($connection, $objectColumns);
		$insertValues = implode(', ', array_map(
			fn (string $column): string => 'NEW.'.$this->quoteIdentifier($connection, $column),
			$objectColumns,
		));

		$hasUuid = in_array('uuid', $identityOnlyColumns, true);
		$insertNullIdReturning = $hasUuid ?
			'RETURNING id, "uuid" INTO NEW.id, NEW."uuid"' :
			'RETURNING id INTO NEW.id';
		$insertExplicitIdReturning = $hasUuid ?
			' RETURNING "uuid" INTO NEW."uuid"' :
			'';

		$identityAssignments = [];
		foreach ($allIdentityColumns as $column) {
			$quoted = $this->quoteIdentifier($connection, $column);
			$identityAssignments[] = sprintf('%s = NEW.%s', $quoted, $quoted);
		}

		$rowAssignments = [];
		foreach ($objectColumns as $column) {
			if (in_array($column, ['id', 'site_id', 'created_date'], true)) {
				continue;
			}
			$quoted = $this->quoteIdentifier($connection, $column);
			$rowAssignments[] = sprintf('%s = NEW.%s', $quoted, $quoted);
		}

		$uuidImmutableGuard = $hasUuid ?
			' IF NEW."uuid" IS DISTINCT FROM OLD."uuid" THEN RAISE EXCEPTION \'object UUIDs are immutable\'; END IF;' :
			'';

		$sequence = $connection->quote($schemaName.'.object_identity');
		$functionKeyword = $replaceFunctions ? 'CREATE OR REPLACE FUNCTION' : 'CREATE FUNCTION';

		return [
			sprintf(
				'CREATE VIEW %s AS SELECT %s FROM %s identity INNER JOIN %s row ON row.id = identity.id AND row.site_id = identity.site_id AND row.created_date = identity.created_date',
				$lookup,
				implode(', ', $select),
				$identity,
				$objects,
			),
			sprintf(
				'%s %s() RETURNS TRIGGER LANGUAGE plpgsql AS $iikiti$ DECLARE sequence_name REGCLASS; BEGIN IF NEW.id IS NULL THEN INSERT INTO %s (%s) VALUES (%s) %s; ELSE INSERT INTO %s (id, %s) VALUES (NEW.id, %s)%s; sequence_name := pg_get_serial_sequence(%s, \'id\')::REGCLASS; PERFORM setval(sequence_name, GREATEST(NEW.id, COALESCE(pg_sequence_last_value(sequence_name), 0)), true); END IF; INSERT INTO %s (%s) VALUES (%s); RETURN NEW; END $iikiti$',
				$functionKeyword,
				$insertFunction,
				$identity,
				$this->quotedColumns($connection, $insertIdentityColumns),
				implode(', ', $identityValues),
				$insertNullIdReturning,
				$identity,
				$this->quotedColumns($connection, $insertIdentityColumns),
				implode(', ', $identityValues),
				$insertExplicitIdReturning,
				$sequence,
				$objects,
				$insertColumns,
				$insertValues,
			),
			sprintf(
				'%s %s() RETURNS TRIGGER LANGUAGE plpgsql AS $iikiti$ BEGIN IF NEW.id <> OLD.id THEN RAISE EXCEPTION \'object IDs are immutable\'; END IF;%s UPDATE %s SET %s WHERE id = OLD.id; UPDATE %s SET %s WHERE id = NEW.id AND site_id = NEW.site_id AND created_date = NEW.created_date; RETURN NEW; END $iikiti$',
				$functionKeyword,
				$updateFunction,
				$uuidImmutableGuard,
				$identity,
				implode(', ', $identityAssignments),
				$objects,
				implode(', ', $rowAssignments),
			),
			sprintf(
				'%s %s() RETURNS TRIGGER LANGUAGE plpgsql AS $iikiti$ BEGIN DELETE FROM %s WHERE id = OLD.id; RETURN OLD; END $iikiti$',
				$functionKeyword,
				$deleteFunction,
				$identity,
			),
			sprintf('CREATE TRIGGER object_lookup_insert INSTEAD OF INSERT ON %s FOR EACH ROW EXECUTE FUNCTION %s()', $lookup, $insertFunction),
			sprintf('CREATE TRIGGER object_lookup_update INSTEAD OF UPDATE ON %s FOR EACH ROW EXECUTE FUNCTION %s()', $lookup, $updateFunction),
			sprintf('CREATE TRIGGER object_lookup_delete INSTEAD OF DELETE ON %s FOR EACH ROW EXECUTE FUNCTION %s()', $lookup, $deleteFunction),
		];
	}

	/**
	 * Builds SQL statements to drop and recreate a site-prefixed
	 * `site_{id}_object_lookup` view and its INSTEAD OF triggers without `site_id`.
	 *
	 * @param list<string>      $objectColumns
	 * @param list<string>      $identityColumns
	 * @param list<string>|null $identityOnlyColumns
	 *
	 * @return list<string>
	 */
	public function buildSiteRefreshSql(
		Connection $connection,
		string $schemaName,
		int $siteId,
		array $objectColumns,
		array $identityColumns = self::IDENTITY_COLUMNS,
		?array $identityOnlyColumns = null,
	): array {
		$this->assertValidIdentifier($schemaName, 'schema');
		$resolvedIdentityOnly = $identityOnlyColumns ?? self::IDENTITY_ONLY_COLUMNS;
		$lookupBase = SiteTableRegistry::formatSiteTableName('object_lookup', $siteId);
		$lookup = $this->qualifiedName($connection, $schemaName, $lookupBase);

		return [
			sprintf('DROP TRIGGER IF EXISTS %s ON %s', $this->quoteIdentifier($connection, $lookupBase.'_insert'), $lookup),
			sprintf('DROP TRIGGER IF EXISTS %s ON %s', $this->quoteIdentifier($connection, $lookupBase.'_update'), $lookup),
			sprintf('DROP TRIGGER IF EXISTS %s ON %s', $this->quoteIdentifier($connection, $lookupBase.'_delete'), $lookup),
			sprintf('DROP VIEW IF EXISTS %s', $lookup),
			...$this->buildSiteCreateSql($connection, $schemaName, $siteId, $objectColumns, $identityColumns, replaceFunctions: true, identityOnlyColumns: $resolvedIdentityOnly),
		];
	}

	/**
	 * Builds SQL statements to create a site-prefixed `site_{id}_object_lookup`
	 * view and its INSTEAD OF trigger functions and triggers without `site_id`.
	 *
	 * @param list<string> $objectColumns
	 * @param list<string> $identityColumns
	 * @param list<string> $identityOnlyColumns
	 *
	 * @return list<string>
	 */
	public function buildSiteCreateSql(
		Connection $connection,
		string $schemaName,
		int $siteId,
		array $objectColumns,
		array $identityColumns = self::IDENTITY_COLUMNS,
		bool $replaceFunctions = false,
		array $identityOnlyColumns = self::IDENTITY_ONLY_COLUMNS,
	): array {
		$this->assertValidIdentifier($schemaName, 'schema');
		$this->assertValidSiteColumns($objectColumns, $identityColumns, $identityOnlyColumns);

		$identityBase = SiteTableRegistry::formatSiteTableName('object_identity', $siteId);
		$objectsBase = SiteTableRegistry::formatSiteTableName('objects', $siteId);
		$lookupBase = SiteTableRegistry::formatSiteTableName('object_lookup', $siteId);

		$identity = $this->qualifiedName($connection, $schemaName, $identityBase);
		$objects = $this->qualifiedName($connection, $schemaName, $objectsBase);
		$lookup = $this->qualifiedName($connection, $schemaName, $lookupBase);

		$select = [];
		foreach ($objectColumns as $column) {
			$quoted = $this->quoteIdentifier($connection, $column);
			if ('id' === $column || in_array($column, $identityColumns, true)) {
				$select[] = sprintf('identity.%s AS %s', $quoted, $quoted);
			} else {
				$select[] = sprintf('row.%s AS %s', $quoted, $quoted);
			}
		}
		foreach ($identityOnlyColumns as $column) {
			$quoted = $this->quoteIdentifier($connection, $column);
			$select[] = sprintf('identity.%s AS %s', $quoted, $quoted);
		}

		$insertFunction = $this->qualifiedName($connection, $schemaName, 'iikiti_'.$lookupBase.'_insert');
		$updateFunction = $this->qualifiedName($connection, $schemaName, 'iikiti_'.$lookupBase.'_update');
		$deleteFunction = $this->qualifiedName($connection, $schemaName, 'iikiti_'.$lookupBase.'_delete');

		$allIdentityColumns = ['created_date', ...$identityColumns];
		$insertIdentityColumns = [...$allIdentityColumns, ...$identityOnlyColumns];
		$identityValues = array_map(
			fn (string $column): string => 'uuid' === $column ?
				sprintf('COALESCE(NEW.%s, gen_random_uuid())', $this->quoteIdentifier($connection, $column)) :
				'NEW.'.$this->quoteIdentifier($connection, $column),
			$insertIdentityColumns,
		);
		$insertColumns = $this->quotedColumns($connection, $objectColumns);
		$insertValues = implode(', ', array_map(
			fn (string $column): string => 'NEW.'.$this->quoteIdentifier($connection, $column),
			$objectColumns,
		));

		$hasUuid = in_array('uuid', $identityOnlyColumns, true);
		$insertNullIdReturning = $hasUuid ?
			'RETURNING id, "uuid" INTO NEW.id, NEW."uuid"' :
			'RETURNING id INTO NEW.id';
		$insertExplicitIdReturning = $hasUuid ?
			' RETURNING "uuid" INTO NEW."uuid"' :
			'';

		$identityAssignments = [];
		foreach ($allIdentityColumns as $column) {
			$quoted = $this->quoteIdentifier($connection, $column);
			$identityAssignments[] = sprintf('%s = NEW.%s', $quoted, $quoted);
		}

		$rowAssignments = [];
		foreach ($objectColumns as $column) {
			if (in_array($column, ['id', 'created_date'], true)) {
				continue;
			}
			$quoted = $this->quoteIdentifier($connection, $column);
			$rowAssignments[] = sprintf('%s = NEW.%s', $quoted, $quoted);
		}

		$uuidImmutableGuard = $hasUuid ?
			' IF NEW."uuid" IS DISTINCT FROM OLD."uuid" THEN RAISE EXCEPTION \'object UUIDs are immutable\'; END IF;' :
			'';

		$sequence = $connection->quote($schemaName.'.'.$identityBase);
		$functionKeyword = $replaceFunctions ? 'CREATE OR REPLACE FUNCTION' : 'CREATE FUNCTION';

		return [
			sprintf(
				'CREATE VIEW %s AS SELECT %s FROM %s identity INNER JOIN %s row ON row.id = identity.id AND row.created_date = identity.created_date',
				$lookup,
				implode(', ', $select),
				$identity,
				$objects,
			),
			sprintf(
				'%s %s() RETURNS TRIGGER LANGUAGE plpgsql AS $iikiti$ DECLARE sequence_name REGCLASS; BEGIN IF NEW.id IS NULL THEN INSERT INTO %s (%s) VALUES (%s) %s; ELSE INSERT INTO %s (id, %s) VALUES (NEW.id, %s)%s; sequence_name := pg_get_serial_sequence(%s, \'id\')::REGCLASS; PERFORM setval(sequence_name, GREATEST(NEW.id, COALESCE(pg_sequence_last_value(sequence_name), 0)), true); END IF; INSERT INTO %s (%s) VALUES (%s); RETURN NEW; END $iikiti$',
				$functionKeyword,
				$insertFunction,
				$identity,
				$this->quotedColumns($connection, $insertIdentityColumns),
				implode(', ', $identityValues),
				$insertNullIdReturning,
				$identity,
				$this->quotedColumns($connection, $insertIdentityColumns),
				implode(', ', $identityValues),
				$insertExplicitIdReturning,
				$sequence,
				$objects,
				$insertColumns,
				$insertValues,
			),
			sprintf(
				'%s %s() RETURNS TRIGGER LANGUAGE plpgsql AS $iikiti$ BEGIN IF NEW.id <> OLD.id THEN RAISE EXCEPTION \'object IDs are immutable\'; END IF;%s UPDATE %s SET %s WHERE id = OLD.id; UPDATE %s SET %s WHERE id = NEW.id AND created_date = NEW.created_date; RETURN NEW; END $iikiti$',
				$functionKeyword,
				$updateFunction,
				$uuidImmutableGuard,
				$identity,
				implode(', ', $identityAssignments),
				$objects,
				implode(', ', $rowAssignments),
			),
			sprintf(
				'%s %s() RETURNS TRIGGER LANGUAGE plpgsql AS $iikiti$ BEGIN DELETE FROM %s WHERE id = OLD.id; RETURN OLD; END $iikiti$',
				$functionKeyword,
				$deleteFunction,
				$identity,
			),
			sprintf('CREATE TRIGGER %s INSTEAD OF INSERT ON %s FOR EACH ROW EXECUTE FUNCTION %s()', $this->quoteIdentifier($connection, $lookupBase.'_insert'), $lookup, $insertFunction),
			sprintf('CREATE TRIGGER %s INSTEAD OF UPDATE ON %s FOR EACH ROW EXECUTE FUNCTION %s()', $this->quoteIdentifier($connection, $lookupBase.'_update'), $lookup, $updateFunction),
			sprintf('CREATE TRIGGER %s INSTEAD OF DELETE ON %s FOR EACH ROW EXECUTE FUNCTION %s()', $this->quoteIdentifier($connection, $lookupBase.'_delete'), $lookup, $deleteFunction),
		];
	}

	/**
	 * Resolves the target schema and fetches current `objects` columns from the database,
	 * then returns the complete list of refresh SQL statements.
	 *
	 * @param list<string>|null $objectColumns
	 * @param list<string>      $identityColumns
	 * @param list<string>|null $identityOnlyColumns
	 *
	 * @return list<string>
	 */
	public function buildRefreshSqlForConnection(
		Connection $connection,
		?string $schemaName = null,
		?array $objectColumns = null,
		array $identityColumns = self::IDENTITY_COLUMNS,
		?array $identityOnlyColumns = null,
	): array {
		$resolvedSchema = $schemaName ?? $this->resolveSchemaName($connection);
		$resolvedColumns = $objectColumns ?? $this->fetchObjectColumns($connection, $resolvedSchema);

		return $this->buildRefreshSql($connection, $resolvedSchema, $resolvedColumns, $identityColumns, $identityOnlyColumns);
	}

	/**
	 * Auto-detects which `IDENTITY_ONLY_COLUMNS` currently exist on `object_identity`
	 * so historical migrations running before `Version20261227120000` do not fail
	 * with `column identity.uuid does not exist`.
	 *
	 * @return list<string>
	 */
	private function resolveExistingIdentityOnlyColumns(Connection $connection, string $schemaName): array
	{
		$columns = $connection->fetchFirstColumn(
			'SELECT column_name FROM information_schema.columns WHERE table_schema = :schema AND table_name = \'object_identity\'',
			['schema' => $schemaName],
		);
		if ([] === $columns) {
			return self::IDENTITY_ONLY_COLUMNS;
		}

		$existing = [];
		foreach ($columns as $column) {
			if (is_string($column) && '' !== $column) {
				$existing[] = $column;
			}
		}

		return array_values(array_intersect(self::IDENTITY_ONLY_COLUMNS, $existing));
	}

	/**
	 * Fetches ordered column names for `objects` in the given schema.
	 *
	 * @return list<string>
	 */
	public function fetchObjectColumns(Connection $connection, string $schemaName): array
	{
		$this->assertValidIdentifier($schemaName, 'schema');

		$columns = $connection->fetchFirstColumn(
			'SELECT column_name FROM information_schema.columns WHERE table_schema = :schema AND table_name = \'objects\' ORDER BY ordinal_position',
			['schema' => $schemaName],
		);

		$result = [];
		foreach ($columns as $column) {
			if (!is_string($column) || '' === $column) {
				continue;
			}
			$result[] = $column;
		}

		return $result;
	}

	public function resolveSchemaName(Connection $connection): string
	{
		$schema = $_ENV['DB_SCHEMA'] ?? $_SERVER['DB_SCHEMA'] ?? getenv('DB_SCHEMA');
		if (!is_string($schema) || '' === $schema) {
			$current = $connection->fetchOne('SELECT current_schema()');
			$schema = is_string($current) ? $current : '';
		}
		$this->assertValidIdentifier($schema, 'schema');

		return $schema;
	}

	/**
	 * @param list<string> $objectColumns
	 * @param list<string> $identityColumns
	 * @param list<string> $identityOnlyColumns
	 */
	private function assertValidColumns(array $objectColumns, array $identityColumns, array $identityOnlyColumns = []): void
	{
		if ([] === $objectColumns) {
			throw new \InvalidArgumentException('Object column list cannot be empty.');
		}
		foreach ($objectColumns as $column) {
			$this->assertValidIdentifier($column, 'column');
		}
		foreach ($identityColumns as $column) {
			$this->assertValidIdentifier($column, 'identity column');
		}
		foreach ($identityOnlyColumns as $column) {
			$this->assertValidIdentifier($column, 'identity-only column');
			if (in_array($column, $objectColumns, true)) {
				throw new \InvalidArgumentException(sprintf('Identity-only column "%s" must not appear in the objects column list.', $column));
			}
		}
		foreach (['id', 'site_id', 'created_date'] as $required) {
			if (!in_array($required, $objectColumns, true)) {
				throw new \InvalidArgumentException(sprintf('Object column list must include "%s".', $required));
			}
		}
		$rowColumns = array_diff($objectColumns, ['id', 'site_id', 'created_date']);
		if ([] === $rowColumns) {
			throw new \InvalidArgumentException('Object column list must include at least one non-key column.');
		}
	}

	/**
	 * @param list<string> $objectColumns
	 * @param list<string> $identityColumns
	 * @param list<string> $identityOnlyColumns
	 */
	private function assertValidSiteColumns(array $objectColumns, array $identityColumns, array $identityOnlyColumns = []): void
	{
		if ([] === $objectColumns) {
			throw new \InvalidArgumentException('Object column list cannot be empty.');
		}
		foreach ([$objectColumns, $identityColumns, $identityOnlyColumns] as $list) {
			foreach ($list as $column) {
				$this->assertValidIdentifier($column, 'column');
				if ('site_id' === $column) {
					throw new \InvalidArgumentException('Site-prefixed tables must not contain a site_id column.');
				}
			}
		}
		foreach ($identityOnlyColumns as $column) {
			if (in_array($column, $objectColumns, true)) {
				throw new \InvalidArgumentException(sprintf('Identity-only column "%s" must not appear in the objects column list.', $column));
			}
		}
		foreach (['id', 'created_date'] as $required) {
			if (!in_array($required, $objectColumns, true)) {
				throw new \InvalidArgumentException(sprintf('Site object column list must include "%s".', $required));
			}
		}
		$rowColumns = array_diff($objectColumns, ['id', 'created_date']);
		if ([] === $rowColumns) {
			throw new \InvalidArgumentException('Site object column list must include at least one non-key column.');
		}
	}

	private function assertValidIdentifier(string $identifier, string $label): void
	{
		if (1 !== preg_match(self::IDENTIFIER_PATTERN, $identifier)) {
			throw new \InvalidArgumentException(sprintf('Invalid PostgreSQL %s identifier "%s".', $label, $identifier));
		}
	}

	/**
	 * @param list<string> $columns
	 */
	private function quotedColumns(Connection $connection, array $columns): string
	{
		return implode(', ', array_map(
			fn (string $column): string => $this->quoteIdentifier($connection, $column),
			$columns,
		));
	}

	private function quoteIdentifier(Connection $connection, string $identifier): string
	{
		return $connection->quoteSingleIdentifier($identifier);
	}

	private function qualifiedName(Connection $connection, string $schema, string $name): string
	{
		return $this->quoteIdentifier($connection, $schema).'.'.$this->quoteIdentifier($connection, $name);
	}
}
