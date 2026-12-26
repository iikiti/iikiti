<?php

declare(strict_types=1);

namespace iikiti\Extension\SemanticSearch\Search;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\TableNotFoundException;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Profiler\ProfilerTimer;
use iikiti\CMS\Search\Entity\SearchIndex;
use iikiti\CMS\Search\Service\SearchParams;
use iikiti\CMS\Search\Strategy\PostgreSQL\PostgreSQLSearchSqlHelper;
use iikiti\Extension\SemanticSearch\Service\SemanticSearchConfig;
use iikiti\Extension\SemanticSearch\Service\VectorCapabilityStatus;
use iikiti\Extension\SemanticSearch\Service\VectorSchemaManager;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Reusable zero-query pgvector "more like this" nearest-objects query.
 * Uses two statements (SourceVectorLoader -> bound literal CAST) so PostgreSQL
 * uses the partial HNSW index instead of falling back to a sequential scan.
 */
final readonly class SimilarObjectsQuery
{
	public function __construct(
		private Connection $connection,
		private VectorSchemaManager $schemaManager,
		private SourceVectorLoader $sourceVectorLoader,
		private VectorQueryRunner $queryRunner,
		private DatabaseTableNameResolver $tableNames,
		private PostgreSQLSearchSqlHelper $sqlHelper = new PostgreSQLSearchSqlHelper(),
		private LoggerInterface $logger = new NullLogger(),
		private ?ProfilerTimer $profilerTimer = null,
	) {
	}

	/**
	 * @param list<string> $allowedTypes
	 *
	 * @return list<array{id: int, type: string, score: float}>
	 */
	public function findSimilar(
		SearchIndex $index,
		SemanticSearchConfig $config,
		VectorCapabilityStatus $capability,
		int $siteId,
		string $sourceObjectType,
		int $sourceObjectId,
		int $limit,
		array $allowedTypes,
		?string $preloadedVectorLiteral = null,
	): array {
		if ($siteId <= 0 || $sourceObjectId <= 0 || [] === $allowedTypes) {
			return [];
		}

		$run = function () use ($index, $config, $capability, $siteId, $sourceObjectType, $sourceObjectId, $limit, $allowedTypes, $preloadedVectorLiteral): array {
				$vectorLiteral = $preloadedVectorLiteral ?? $this->sourceVectorLoader->loadAverageVectorLiteral(
					$index->getSlug(),
					$sourceObjectType,
					$sourceObjectId,
					$config,
				);
				if (null === $vectorLiteral) {
					return [];
				}

				$schema = $this->tableNames->getSchema();
				$indexTable = $this->sqlHelper->getIndexTableName($index, $schema);
				$embTable = $this->schemaManager->getTableName();
				$castType = $this->schemaManager->vectorCastType($config->dimensions, $capability)
					?? sprintf('vector(%d)', $config->dimensions);

				$resolvedLimit = max(1, min(60, $limit));
				$chunkCandidateLimit = max(60, $resolvedLimit * $config->candidateMultiplier * 4);
				$efSearch = max(100, min(1000, $chunkCandidateLimit));
				$maxDistance = max(0.0, min(2.0, 1.0 - $config->minSimilarity));

				$providerQuoted = $this->connection->quote($config->provider);
				$modelQuoted = $this->connection->quote($config->model);
				$dimensionsInt = $config->dimensions;
				$distanceExpr = sprintf('emb.embedding::%s <=> CAST(:query_vector AS %s)', $castType, $castType);

				// Viewer-independent SQL: site scope + denied types + allowed types + public assets only.
				// Per-viewer section access rules are enforced in PHP by RelatedItemAccessFilter.
				$params = new SearchParams(limit: $resolvedLimit)->withAssetAccess(
					siteId: $siteId,
					includePrivate: false,
					includeAllSites: false,
					allowedTypes: $allowedTypes,
					viewerAuthenticated: false,
					viewerIsSiteAdmin: false,
					viewerGroupIds: [],
					siteDefaultAccessMode: 'public',
					siteDefaultGroupIds: [],
					applySectionAccess: false,
				);

				$boundParams = [
					'index_slug' => $index->getSlug(),
					'query_vector' => $vectorLiteral,
					'src_id' => $sourceObjectId,
					'src_type' => strtolower(trim($sourceObjectType)),
					'chunk_candidate_limit' => $chunkCandidateLimit,
					'max_distance' => $maxDistance,
					'limit' => $resolvedLimit,
				];
				$securityClause = $this->sqlHelper->buildSecurityAndFilterClause($params, 'indexed', $schema, $boundParams);

				$sql = sprintf(
					'WITH semantic_chunks AS ('.
					'SELECT emb.object_type, emb.object_id, (%s) AS distance '.
					'FROM %s emb '.
					'INNER JOIN %s indexed ON lower(indexed.object_type) = lower(emb.object_type) AND indexed.object_id = emb.object_id '.
					'WHERE emb.index_slug = :index_slug AND emb.provider = %s AND emb.model = %s AND emb.dimensions = %d '.
					'AND NOT (emb.object_id = :src_id AND lower(emb.object_type) = :src_type)%s '.
					'ORDER BY %s ASC LIMIT :chunk_candidate_limit'.
					'), semantic_agg AS ('.
					'SELECT sc.object_type, sc.object_id, MIN(sc.distance) AS min_distance '.
					'FROM semantic_chunks sc '.
					'GROUP BY sc.object_type, sc.object_id '.
					'HAVING MIN(sc.distance) <= CAST(:max_distance AS double precision)'.
					') '.
					'SELECT object_type, object_id, (1.0 - min_distance) AS sem_score '.
					'FROM semantic_agg '.
					'ORDER BY min_distance ASC, object_id ASC LIMIT :limit',
					$distanceExpr,
					$embTable,
					$indexTable,
					$providerQuoted,
					$modelQuoted,
					$dimensionsInt,
					$securityClause,
					$distanceExpr,
				);

				try {
					$rows = $this->queryRunner->run(
						$this->connection,
						$efSearch,
						$capability,
						'iikiti_similar_objects_sp',
						fn (Connection $conn): array => $conn->executeQuery(
							$sql,
							$boundParams,
							$this->sqlHelper->resolveParameterTypes($boundParams),
						)->fetchAllAssociative(),
					);
				} catch (TableNotFoundException) {
					return [];
				} catch (\Throwable $exception) {
					$this->logger->warning('SimilarObjectsQuery failed: '.$exception->getMessage(), [
						'index' => $index->getSlug(),
						'sourceObjectId' => $sourceObjectId,
					]);

					return [];
				}

				$results = [];
				foreach ($rows as $row) {
					$id = (int) ($row['object_id'] ?? 0);
					$type = strtolower((string) ($row['object_type'] ?? ''));
					if ($id <= 0 || '' === $type) {
						continue;
					}
					$results[] = [
						'id' => $id,
						'type' => $type,
						'score' => round((float) ($row['sem_score'] ?? 0.0), 6),
					];
				}

				return $results;
		};

		return null !== $this->profilerTimer ?
			$this->profilerTimer->measure('iikiti.related_content.vector', $run, 'related_content') :
			$run();
	}

	/**
	 * Scores a specific candidate ID list against the source vector for re-ranking.
	 *
	 * @param list<int> $candidateIds
	 *
	 * @return array<int, float> Map of objectId => similarity score
	 */
	public function scoreCandidates(
		string $indexSlug,
		SemanticSearchConfig $config,
		VectorCapabilityStatus $capability,
		string $sourceObjectType,
		int $sourceObjectId,
		array $candidateIds,
	): array {
		$uniqueIds = array_values(array_unique(array_filter($candidateIds, static fn (int $id): bool => $id > 0)));
		if ([] === $uniqueIds || !$capability->schemaReady) {
			return [];
		}

		$vectorLiteral = $this->sourceVectorLoader->loadAverageVectorLiteral(
			$indexSlug,
			$sourceObjectType,
			$sourceObjectId,
			$config,
		);
		if (null === $vectorLiteral) {
			return [];
		}

		$embTable = $this->schemaManager->getTableName();
		$castType = $this->schemaManager->vectorCastType($config->dimensions, $capability)
			?? sprintf('vector(%d)', $config->dimensions);

		try {
			$rows = $this->connection->fetchAllAssociative(
				sprintf(
					'SELECT object_id, (1.0 - MIN(embedding::%s <=> CAST(:query_vector AS %s))) AS sem_score '.
					'FROM %s '.
					'WHERE index_slug = :index_slug AND provider = :provider AND model = :model '.
					'AND dimensions = :dimensions AND object_id IN (:ids) '.
					'GROUP BY object_id',
					$castType,
					$castType,
					$embTable,
				),
				[
					'query_vector' => $vectorLiteral,
					'index_slug' => $indexSlug,
					'provider' => $config->provider,
					'model' => $config->model,
					'dimensions' => $config->dimensions,
					'ids' => $uniqueIds,
				],
				[
					'ids' => ArrayParameterType::INTEGER,
				],
			);
		} catch (\Throwable) {
			return [];
		}

		$scores = [];
		foreach ($rows as $row) {
			$scores[(int) $row['object_id']] = (float) $row['sem_score'];
		}

		return $scores;
	}
}
