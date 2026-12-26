<?php

declare(strict_types=1);

namespace iikiti\CMS\Search\Strategy\PostgreSQL;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Query\QueryBuilder as DbalQueryBuilder;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Query\Table\TableRegistry;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Search\Entity\SearchIndex;
use iikiti\CMS\Search\Entity\SearchIndexField;
use iikiti\CMS\Search\Enum\SearchFieldSourceType;
use iikiti\CMS\Search\Enum\SearchIndexType;
use iikiti\CMS\Search\Exception\SystemLockedException;
use iikiti\CMS\Search\Service\SearchHit;
use iikiti\CMS\Search\Service\SearchParams;
use iikiti\CMS\Search\Service\SearchResult;
use iikiti\CMS\Search\Strategy\ContextAwareAutocompleteInterface;
use iikiti\CMS\Search\Strategy\SearchEngineInterface;
use iikiti\CMS\Search\Table\SearchIndexTableProvider;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * PostgreSQL full-text search engine adapter.
 *
 * Builds per-index tables with a `TSVECTOR` column and a `GIN` index,
 * leveraging the PostgreSQL text search parser, dictionaries (stop words,
 * snowball stemmers), and the `pg_trgm` extension for trigram-based
 * autocomplete.
 *
 * The tsvector column is populated from the index's field definitions:
 * `column` fields read directly from the `objects` table, `property` fields
 * are joined from the `object_properties` table, `virtual` fields use a
 * user-defined SQL expression, and `alias` fields delegate to their target.
 */
final class PostgreSQLSearchEngine implements SearchEngineInterface, ContextAwareAutocompleteInterface
{
	private const WEIGHT_MAP = ['A', 'B', 'C', 'D'];

	private readonly PostgreSQLSearchSqlHelper $sqlHelper;

	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		#[Autowire('%env(DB_SCHEMA)%')]
		private readonly string $schema = '',
		?PostgreSQLSearchSqlHelper $sqlHelper = null,
		private readonly ?TableRegistry $tableRegistry = null,
		private readonly ?SearchIndexTableProvider $tableProvider = null,
	) {
		$this->sqlHelper = $sqlHelper ?? new PostgreSQLSearchSqlHelper();
	}

	public function getName(): string
	{
		return 'postgresql';
	}

	public function getLabel(): string
	{
		return 'PostgreSQL Full-Text Search';
	}

	public function supportsPlatform(AbstractPlatform $platform): bool
	{
		return $platform instanceof PostgreSQLPlatform;
	}

	public function getDefaultLanguage(): string
	{
		return 'english';
	}

	public function getIndexTableName(SearchIndex $config): string
	{
		return $this->sqlHelper->getIndexTableName($config, $this->schema);
	}

	public function buildIndexColumns(SearchIndex $config): array
	{
		return [
			'object_type VARCHAR(64) NOT NULL',
			'object_id BIGINT NOT NULL',
			'search_vector TSVECTOR',
			'data JSONB DEFAULT \'{}\'',
			'PRIMARY KEY (object_type, object_id)',
		];
	}

	public function createIndex(SearchIndex $config): void
	{
		$connection = $this->entityManager->getConnection();
		$tableName = $this->getIndexTableName($config);
		$slug = $this->sqlHelper->sanitizeIdentifier($config->getSlug());

		$connection->executeStatement('CREATE EXTENSION IF NOT EXISTS pg_trgm');

		$columns = implode(', ', $this->buildIndexColumns($config));

		$connection->executeStatement(sprintf(
			'CREATE TABLE IF NOT EXISTS %s (%s, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL DEFAULT NOW(), updated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL DEFAULT NOW())',
			$tableName,
			$columns
		));

		$connection->executeStatement(sprintf(
			'CREATE INDEX IF NOT EXISTS idx_%s_gin ON %s USING GIN (search_vector)',
			$slug,
			$tableName
		));

		// Enable trigram index for autocomplete on title/name display fields when opted in.
		if ($this->hasTrigramLayer($config)) {
			$connection->executeStatement(sprintf(
				"CREATE INDEX IF NOT EXISTS idx_%s_trgm ON %s USING GIN ((COALESCE(NULLIF(data->>'title', ''), data->>'name')) gin_trgm_ops)",
				$slug,
				$tableName
			));
		}

		$unqualified = 'search_'.$slug;
		$this->tableRegistry?->registerRuntime(SearchIndexTableProvider::definitionForTable($unqualified));
		$this->tableProvider?->invalidateCache();
	}

	public function dropIndex(SearchIndex $config): void
	{
		if ($config->isSystemLocked()) {
			throw SystemLockedException::cannotDelete($config->getSlug());
		}

		$connection = $this->entityManager->getConnection();
		$tableName = $this->getIndexTableName($config);

		$connection->executeStatement(sprintf('DROP TABLE IF EXISTS %s', $tableName));

		$unqualified = 'search_'.$this->sqlHelper->sanitizeIdentifier($config->getSlug());
		$this->tableRegistry?->unregisterRuntime($unqualified);
		$this->tableProvider?->invalidateCache();
	}

	public function rebuildIndex(SearchIndex $config): void
	{
		$this->createIndex($config);
		$connection = $this->entityManager->getConnection();
		$tableName = $this->getIndexTableName($config);

		$qb = $this->buildReindexQuery($config);
		$results = $qb->executeQuery()->fetchAllAssociative();

		$this->runTransactional($connection, function () use ($connection, $tableName, $results): void {
			$connection->executeStatement(sprintf('TRUNCATE TABLE %s', $tableName));

			if ([] === $results) {
				return;
			}

			// Batch upserts for performance
			$batchSize = 500;
			$batches = array_chunk($results, $batchSize);

			foreach ($batches as $batch) {
				$values = [];
				$params = [];
				foreach ($batch as $i => $row) {
					$values[] = sprintf('(:type_%d, :id_%d, :vector_%d, :data_%d)', $i, $i, $i, $i);
					$params['type_'.$i] = $row['object_type'];
					$params['id_'.$i] = $row['object_id'];
					$params['vector_'.$i] = $row['search_vector'];
					$params['data_'.$i] = $row['data'];
				}

				$connection->executeStatement(sprintf(
					'INSERT INTO %s (object_type, object_id, search_vector, data) VALUES %s ON CONFLICT (object_type, object_id) DO UPDATE SET search_vector = EXCLUDED.search_vector, data = EXCLUDED.data',
					$tableName,
					implode(', ', $values)
				), $params);
			}
		});
	}

	public function reindexObject(SearchIndex $config, DbObject $object): void
	{
		$connection = $this->entityManager->getConnection();
		$tableName = $this->getIndexTableName($config);

		$this->executeInSavepoint($connection, function () use ($config, $object, $connection, $tableName): void {
			$regclass = $connection->fetchOne('SELECT to_regclass(:table)', ['table' => $tableName]);
			if (false === $regclass || null === $regclass || '' === (string) $regclass) {
				$this->createIndex($config);
			}

			$qb = $this->buildReindexQuery($config);
			$qb->andWhere('o.id = :object_id');
			$qb->setParameter('object_id', $object->getId());

			$row = $qb->executeQuery()->fetchAssociative();

			if (false === $row) {
				return;
			}

			$connection->executeStatement(sprintf(
				'INSERT INTO %s (object_type, object_id, search_vector, data) VALUES (:type, :id, :vector, :data) ON CONFLICT (object_type, object_id) DO UPDATE SET search_vector = EXCLUDED.search_vector, data = EXCLUDED.data',
				$tableName
			), [
				'type' => $row['object_type'],
				'id' => $row['object_id'],
				'vector' => $row['search_vector'],
				'data' => $row['data'],
			]);
		});
	}

	public function resolveObjectType(DbObject $object): string
	{
		$explicit = $object->getType();
		if (null !== $explicit && '' !== trim($explicit)) {
			return strtolower(trim($explicit));
		}

		try {
			$metadata = $this->entityManager->getClassMetadata($object::class);
			if (is_string($metadata->discriminatorValue) && '' !== trim($metadata->discriminatorValue)) {
				return strtolower(trim($metadata->discriminatorValue));
			}
		} catch (\Throwable) {
		}

		return strtolower(new \ReflectionClass($object)->getShortName());
	}

	public function removeFromIndex(SearchIndex $config, DbObject $object): void
	{
		$objectId = $object->getId();
		if (null === $objectId) {
			return;
		}

		$this->removeFromIndexByIdentity($config, $this->resolveObjectType($object), $objectId);
	}

	public function removeFromIndexByIdentity(SearchIndex $config, string $objectType, int|string $objectId): void
	{
		$normalizedType = strtolower(trim($objectType));
		if ('' === $normalizedType) {
			return;
		}

		$connection = $this->entityManager->getConnection();
		$tableName = $this->getIndexTableName($config);

		try {
			$this->executeInSavepoint($connection, static function () use ($connection, $tableName, $normalizedType, $objectId): void {
				$connection->executeStatement(sprintf(
					'DELETE FROM %s WHERE lower(object_type) = :type AND object_id = :id',
					$tableName
				), [
					'type' => $normalizedType,
					'id' => $objectId,
				]);
			});
		} catch (TableNotFoundException) {
		}
	}

	public function search(SearchIndex $config, SearchParams $params, string $query): SearchResult
	{
		$startedAt = hrtime(true);
		$connection = $this->entityManager->getConnection();
		$tableName = $this->getIndexTableName($config);
		$limit = max(1, $params->limit ?? 20);
		$offset = max(0, $params->offset ?? 0);

		$language = $this->sqlHelper->sanitizeLanguage(
			$params->language ?? $config->getLanguage(),
			$this->getDefaultLanguage(),
		);

		$boundParams = [
			'limit' => $limit,
			'offset' => $offset,
		];
		$tsQueryExpr = $this->sqlHelper->buildTsQueryExpression($params, $language, $boundParams, 'query', $query);
		$boostExpr = $this->sqlHelper->buildBoostMultiplierExpression($params, 'indexed.object_type', 'indexed.object_id', $boundParams);
		$securityAndFilter = $this->sqlHelper->buildSecurityAndFilterClause($params, 'indexed', $this->schema, $boundParams);

		$headlineSelect = $params->highlight ?
			', '.$this->sqlHelper->buildHeadlineExpression($config, $language, $tsQueryExpr, 'indexed').' AS headline' :
			'';

		$sql = sprintf(
			'SELECT indexed.object_type, indexed.object_id, indexed.data, (ts_rank(indexed.search_vector, %s) * %s) AS rank, COUNT(*) OVER() AS total_count%s '.
			'FROM %s indexed WHERE indexed.search_vector @@ %s%s '.
			'ORDER BY rank DESC, indexed.object_id ASC LIMIT :limit OFFSET :offset',
			$tsQueryExpr,
			$boostExpr,
			$headlineSelect,
			$tableName,
			$tsQueryExpr,
			$securityAndFilter,
		);

		try {
			/** @var list<array<string,mixed>> $rows */
			$rows = $this->executeInSavepoint(
				$connection,
				fn (): array => $connection->executeQuery(
					$sql,
					$boundParams,
					$this->sqlHelper->resolveParameterTypes($boundParams),
				)->fetchAllAssociative(),
			);
		} catch (TableNotFoundException) {
			return new SearchResult(
				hits: [],
				total: 0,
				limit: $limit,
				offset: $offset,
				elapsedMs: (hrtime(true) - $startedAt) / 1_000_000,
				mode: SearchParams::MODE_LEXICAL,
			);
		}

		$hits = [];
		$total = 0;
		foreach ($rows as $row) {
			if (isset($row['total_count'])) {
				$total = (int) $row['total_count'];
			}
			$highlights = [];
			if ($params->highlight && isset($row['headline']) && is_string($row['headline']) && '' !== $row['headline']) {
				$formatted = $this->sqlHelper->formatHeadline($row['headline']);
				if ('' !== $formatted) {
					$highlights['snippet'] = $formatted;
				}
			}
			$hits[] = new SearchHit(
				id: $row['object_id'],
				type: $row['object_type'],
				rank: (float) $row['rank'],
				data: $this->sqlHelper->parseJsonb($row['data'] ?? null),
				highlights: $highlights,
			);
		}

		return new SearchResult(
			hits: $hits,
			total: [] === $rows ? 0 : ($total > 0 ? $total : count($hits)),
			limit: $limit,
			offset: $offset,
			elapsedMs: (hrtime(true) - $startedAt) / 1_000_000,
			mode: SearchParams::MODE_LEXICAL,
		);
	}

	public function autocompleteWithParams(SearchIndex $config, string $query, int $limit, SearchParams $params): array
	{
		return $this->autocomplete($config, $query, $limit, $params);
	}

	public function autocomplete(SearchIndex $config, string $query, int $limit, ?SearchParams $params = null): array
	{
		$connection = $this->entityManager->getConnection();
		$tableName = $this->getIndexTableName($config);

		$resolvedParams = $params;
		if (null === $resolvedParams) {
			$siteId = null;
			try {
				if (SiteRegistry::isInitialized() && SiteRegistry::hasCurrent()) {
					$siteId = SiteRegistry::getCurrent()->getId();
				}
			} catch (\Throwable) {
			}
			$resolvedParams = new SearchParams(limit: $limit)->withAssetAccess($siteId, false, false);
		}

		$labelExpr = "COALESCE(NULLIF(indexed.data->>'title', ''), indexed.data->>'name')";
		$boundParams = [
			'pattern' => $this->sqlHelper->escapeLikePattern($query).'%',
			'query' => $query,
			'limit' => max(1, $limit),
		];
		$securityClause = $this->sqlHelper->buildSecurityAndFilterClause($resolvedParams, 'indexed', $this->schema, $boundParams);

		$sql = sprintf(
			'SELECT indexed.object_type, indexed.object_id, %s AS label '.
			'FROM %s indexed WHERE lower(indexed.object_type) NOT IN (\'uploadeddigitalasset\', \'externaldigitalasset\') '.
			"AND %s IS NOT NULL AND %s ILIKE :pattern ESCAPE '\'%s ".
			'ORDER BY similarity(%s, :query) DESC LIMIT :limit',
			$labelExpr,
			$tableName,
			$labelExpr,
			$labelExpr,
			$securityClause,
			$labelExpr,
		);

		try {
			/** @var list<array<string,mixed>> $rows */
			$rows = $this->executeInSavepoint(
				$connection,
				fn (): array => $connection->executeQuery(
					$sql,
					$boundParams,
					$this->sqlHelper->resolveParameterTypes($boundParams),
				)->fetchAllAssociative(),
			);
		} catch (TableNotFoundException) {
			return [];
		}

		$suggestions = [];
		foreach ($rows as $row) {
			$suggestions[] = [
				'id' => $row['object_id'],
				'type' => $row['object_type'],
				'label' => (string) $row['label'],
			];
		}

		return $suggestions;
	}

	public function buildReindexQuery(SearchIndex $config): DbalQueryBuilder
	{
		$connection = $this->entityManager->getConnection();
		$qb = $connection->createQueryBuilder();

		$tsVectorExpr = $this->buildTsVectorExpression($config);
		$dataExpr = $this->buildDataExpression($config);
		$joins = $this->buildPropertyJoins($config);
		$prefix = $this->sqlHelper->resolveSchemaPrefix($this->schema);

		$fromTable = sprintf('%sobjects', $prefix);

		$qb->select(sprintf(
			'o.type AS object_type, o.id AS object_id, %s AS search_vector, %s AS data',
			$tsVectorExpr,
			$dataExpr
		))->from($fromTable, 'o')->
			where("lower(o.type) <> 'apitoken'");

		if (SearchIndexType::Admin !== $config->getType()) {
			$qb->andWhere('(o.is_published IS NULL OR (o.is_published = true AND (o.unpublish_at IS NULL OR o.unpublish_at > CURRENT_TIMESTAMP)))');
		}

		foreach ($joins as $alias => $join) {
			$qb->leftJoin('o', $join['table'], $alias, $join['condition']);
			foreach ($join['params'] as $key => $value) {
				$qb->setParameter($key, $value);
			}
		}

		return $qb;
	}

	/**
	 * Build the tsvector SQL expression from field definitions.
	 */
	private function buildTsVectorExpression(SearchIndex $config): string
	{
		$language = $this->sqlHelper->sanitizeLanguage($config->getLanguage(), $this->getDefaultLanguage());
		$parts = [];

		foreach ($config->getFields() as $field) {
			$fieldExpr = $this->buildFieldExpression($field);
			$weight = self::WEIGHT_MAP[max(0, min($field->getWeight() - 1, 3))];
			$fieldLanguage = $field->getLanguage();
			$fieldLang = $this->sqlHelper->sanitizeLanguage(null !== $fieldLanguage && '' !== $fieldLanguage ? $fieldLanguage : $language, $language);

			$parts[] = sprintf(
				"setweight(to_tsvector('%s', COALESCE((%s)::text, '')), '%s')",
				$fieldLang,
				$fieldExpr,
				$weight
			);
		}

		if ([] === $parts) {
			return "to_tsvector('english', '')";
		}

		return implode(' || ', $parts);
	}

	/**
	 * Build the SQL expression for a single field's data.
	 */
	private function buildFieldExpression(SearchIndexField $field): string
	{
		return match ($field->getSourceType()) {
			SearchFieldSourceType::Column => sprintf('o.%s', $this->sqlHelper->assertSafeObjectColumn($field->getSource())),
			SearchFieldSourceType::Property => sprintf(
				"(CASE WHEN jsonb_typeof(%1\$s.value::jsonb) = 'string' THEN %1\$s.value::jsonb #>> '{}' ELSE COALESCE(%1\$s.value::text, '') END)",
				$this->getPropertyAlias($field->getSource())
			),
			SearchFieldSourceType::Virtual => throw new \InvalidArgumentException('Virtual SQL search fields are not supported by PostgreSQLSearchEngine.'),
			SearchFieldSourceType::Alias => sprintf('o.%s', $this->sqlHelper->assertSafeObjectColumn($field->getSource())),
		};
	}

	/**
	 * @return array<string,array{table:string, condition:string, params:array<string,mixed>}>
	 */
	private function buildPropertyJoins(SearchIndex $config): array
	{
		$prefix = $this->sqlHelper->resolveSchemaPrefix($this->schema);
		$joins = [];

		foreach ($config->getFields() as $field) {
			if (SearchFieldSourceType::Property !== $field->getSourceType()) {
				continue;
			}

			$alias = $this->getPropertyAlias($field->getSource());
			$propName = $field->getSource();
			$paramKey = 'prop_'.preg_replace('/[^a-zA-Z0-9_]+/', '_', $propName);

			$joins[$alias] = [
				'table' => sprintf('%sobject_properties', $prefix),
				'condition' => sprintf('%s.object_id = o.id AND %s.name = :'.$paramKey.' AND %s.secret = FALSE', $alias, $alias, $alias),
				'params' => [$paramKey => $propName],
			];
		}

		return $joins;
	}

	private function getPropertyAlias(string $propertyName): string
	{
		return 'p_'.preg_replace('/[^a-zA-Z0-9_]+/', '_', $propertyName);
	}

	/**
	 * Build a JSONB object from field expressions for stored/display data.
	 */
	private function buildDataExpression(SearchIndex $config): string
	{
		$fieldExpressions = [];

		foreach ($config->getFields() as $field) {
			if (SearchFieldSourceType::Property === $field->getSourceType() && 'extracted_text' === $field->getSource()) {
				continue;
			}
			$safeName = $this->sqlHelper->assertSafeFieldName($field->getName());
			$fieldExpr = $this->buildFieldExpression($field);
			$fieldExpressions[] = sprintf("'%s', COALESCE((%s)::text, '')", $safeName, $fieldExpr);
		}

		if ([] === $fieldExpressions) {
			return "'{}'::jsonb";
		}

		return 'jsonb_build_object('.implode(', ', $fieldExpressions).')';
	}

	private function hasTrigramLayer(SearchIndex $config): bool
	{
		return true === $config->getOption('use_trgm', false);
	}

	/**
	 * Execute a closure within a savepoint when an outer transaction is already active.
	 *
	 * @template T
	 *
	 * @param callable(): T $callback
	 *
	 * @return T
	 */
	private function executeInSavepoint(Connection $connection, callable $callback): mixed
	{
		$useSavepoint = $connection->isTransactionActive() && $connection->getDatabasePlatform()->supportsSavepoints();
		if (!$useSavepoint) {
			return $callback();
		}

		$savepoint = 'iikiti_pg_search_sp';
		$connection->createSavepoint($savepoint);
		try {
			$result = $callback();
			$connection->releaseSavepoint($savepoint);

			return $result;
		} catch (\Throwable $exception) {
			try {
				$connection->rollbackSavepoint($savepoint);
			} catch (\Throwable) {
			}
			throw $exception;
		}
	}

	private function runTransactional(Connection $connection, callable $callback): void
	{
		if ($connection->isTransactionActive()) {
			$this->executeInSavepoint($connection, static function () use ($callback): null {
				$callback();

				return null;
			});

			return;
		}

		$connection->beginTransaction();
		try {
			$callback();
			$connection->commit();
		} catch (\Throwable $exception) {
			if ($connection->isTransactionActive()) {
				try {
					$connection->rollBack();
				} catch (\Throwable) {
				}
			}
			throw $exception;
		}
	}
}
