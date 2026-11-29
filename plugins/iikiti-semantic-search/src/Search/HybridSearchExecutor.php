<?php

declare(strict_types=1);

namespace iikiti\Extension\SemanticSearch\Search;

use Doctrine\DBAL\Exception\TableNotFoundException;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Search\Entity\SearchIndex;
use iikiti\CMS\Search\Service\SearchHit;
use iikiti\CMS\Search\Service\SearchParams;
use iikiti\CMS\Search\Service\SearchResult;
use iikiti\CMS\Search\Strategy\PostgreSQL\PostgreSQLSearchEngine;
use iikiti\CMS\Search\Strategy\PostgreSQL\PostgreSQLSearchSqlHelper;
use iikiti\Extension\SemanticSearch\Embedding\QueryEmbeddingCache;
use iikiti\Extension\SemanticSearch\Service\SemanticSearchConfig;
use iikiti\Extension\SemanticSearch\Service\SemanticSearchConfigResolver;
use iikiti\Extension\SemanticSearch\Service\VectorSchemaManager;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Executes hybrid (tsvector + pgvector RRF) and pure semantic searches with
 * transparent fallback to PostgreSQL lexical FTS whenever pgvector, plugin
 * activation, provider configuration, or upstream embedding requests fail.
 */
final class HybridSearchExecutor
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly PostgreSQLSearchEngine $lexicalEngine,
		private readonly SemanticSearchConfigResolver $configResolver,
		private readonly PluginActivationChecker $activationChecker,
		private readonly VectorSchemaManager $schemaManager,
		private readonly QueryEmbeddingCache $queryCache,
		private readonly DatabaseTableNameResolver $tableNames,
		private readonly PostgreSQLSearchSqlHelper $sqlHelper = new PostgreSQLSearchSqlHelper(),
		private readonly LoggerInterface $logger = new NullLogger(),
	) {
	}

	public function search(SearchIndex $index, SearchParams $params, string $query): SearchResult
	{
		$requestedMode = $params->mode ?? SearchParams::MODE_HYBRID;
		if (SearchParams::MODE_LEXICAL === $requestedMode) {
			return $this->lexicalEngine->search($index, $params, $query);
		}

		$application = $this->configResolver->resolveApplication();
		if (!$this->activationChecker->isActiveForApplication(SemanticSearchConfig::PLUGIN_SLUG, $application)) {
			return $this->degradeToLexical($index, $params, $query, 'Semantic search plugin is not active for this application.');
		}

		$config = $this->configResolver->resolveForApplication($application);
		if (!$config->isConfigured()) {
			return $this->degradeToLexical($index, $params, $query, 'Embedding provider is not configured.');
		}
		if (!$config->isEndpointAllowed()) {
			return $this->degradeToLexical($index, $params, $query, 'Embedding provider endpoint is blocked by private-network policy.');
		}

		$capability = $this->schemaManager->probeCapability();
		if (!$capability->schemaReady) {
			return $this->degradeToLexical($index, $params, $query, $capability->message);
		}

		try {
			$vector = $this->queryCache->getQueryEmbedding($query, $config);
			$vectorLiteral = $this->schemaManager->formatVectorLiteral($vector, $config->dimensions);
		} catch (\Throwable $exception) {
			$this->logger->warning('Semantic query embedding failed; degrading to lexical search: '.$exception->getMessage(), [
				'index' => $index->getSlug(),
				'provider' => $config->provider,
			]);

			return $this->degradeToLexical($index, $params, $query, 'Embedding provider request failed.');
		}

		$startedAt = hrtime(true);
		$schema = $this->tableNames->getSchema();
		$indexTable = $this->sqlHelper->getIndexTableName($index, $schema);
		$embTable = $this->schemaManager->getTableName();
		$limit = max(1, (int) ($params->limit ?? 20));
		$offset = max(0, (int) ($params->offset ?? 0));
		$candidateLimit = min(500, max(60, ($limit + $offset) * $config->candidateMultiplier));
		$chunkCandidateLimit = $candidateLimit * 4;
		$efSearch = max(100, min(1000, $chunkCandidateLimit));
		$maxDistance = max(0.0, min(2.0, 1.0 - $config->minSimilarity));

		$castType = $this->schemaManager->vectorCastType($config->dimensions, $capability)
			?? sprintf('vector(%d)', $config->dimensions);
		$connection = $this->entityManager->getConnection();

		// Literal provider/model/dimensions predicates match the partial HNSW index definition.
		$providerQuoted = $connection->quote($config->provider);
		$modelQuoted = $connection->quote($config->model);
		$dimensionsInt = $config->dimensions;
		$distanceExpr = sprintf('emb.embedding::%s <=> CAST(:query_vector AS %s)', $castType, $castType);

		$boundParams = [
			'index_slug' => $index->getSlug(),
			'query_vector' => $vectorLiteral,
			'chunk_candidate_limit' => $chunkCandidateLimit,
			'candidate_limit' => $candidateLimit,
			'max_distance' => $maxDistance,
			'limit' => $limit,
			'offset' => $offset,
		];
		$securityAndFilter = $this->sqlHelper->buildSecurityAndFilterClause($params, 'indexed', $schema, $boundParams);

		$language = $this->sqlHelper->sanitizeLanguage(
			$params->language ?? $index->getLanguage(),
			$this->lexicalEngine->getDefaultLanguage(),
		);
		$func = 'websearch_to_tsquery' === $params->queryType ? 'WEBSEARCH_TO_TSQUERY' : 'PLAINTO_TSQUERY';
		$tsQueryExpr = sprintf("%s('%s', :query)", $func, $language);
		$headlineSelect = $params->highlight
			? ', '.$this->sqlHelper->buildHeadlineExpression($index, $language, $tsQueryExpr, 'indexed').' AS headline'
			: '';

		$semanticCte = sprintf(
			'semantic_chunks AS ('.
			'SELECT indexed.object_type, indexed.object_id, (%s) AS distance '.
			'FROM %s emb '.
			'INNER JOIN %s indexed ON lower(indexed.object_type) = lower(emb.object_type) AND indexed.object_id = emb.object_id '.
			'WHERE emb.index_slug = :index_slug AND emb.provider = %s AND emb.model = %s AND emb.dimensions = %d%s '.
			'ORDER BY %s ASC LIMIT :chunk_candidate_limit'.
			'), '.
			'semantic_agg AS ('.
			'SELECT sc.object_type, sc.object_id, MIN(sc.distance) AS min_distance '.
			'FROM semantic_chunks sc '.
			'GROUP BY sc.object_type, sc.object_id '.
			'HAVING MIN(sc.distance) <= CAST(:max_distance AS double precision)'.
			'), '.
			'semantic_candidates AS ('.
			'SELECT agg.object_type, agg.object_id, indexed.data, (1.0 - agg.min_distance) AS sem_score, '.
			'ROW_NUMBER() OVER (ORDER BY agg.min_distance ASC, agg.object_id ASC) AS sem_rank%s '.
			'FROM semantic_agg agg '.
			'INNER JOIN %s indexed ON indexed.object_type = agg.object_type AND indexed.object_id = agg.object_id '.
			'ORDER BY agg.min_distance ASC, agg.object_id ASC LIMIT :candidate_limit'.
			')',
			$distanceExpr,
			$embTable,
			$indexTable,
			$providerQuoted,
			$modelQuoted,
			$dimensionsInt,
			$securityAndFilter,
			$distanceExpr,
			$headlineSelect,
			$indexTable,
		);

		if (SearchParams::MODE_SEMANTIC === $requestedMode) {
			if (str_contains($headlineSelect, ':query')) {
				$boundParams['query'] = $query;
			}
			$sql = sprintf(
				'WITH %s SELECT object_type, object_id, data, sem_score AS rrf_score, '.
				'NULL::double precision AS lex_score, NULL::bigint AS lex_rank, sem_score, sem_rank, '.
				'COUNT(*) OVER() AS total_count%s '.
				'FROM semantic_candidates '.
				'ORDER BY sem_score DESC, object_id ASC LIMIT :limit OFFSET :offset',
				$semanticCte,
				$params->highlight ? ', headline' : '',
			);
		} else {
			$boundParams['query'] = $query;
			$boundParams['rrf_k'] = $config->rrfK;
			$boundParams['lex_weight'] = $config->lexicalWeight;
			$boundParams['sem_weight'] = $config->semanticWeight;

			$lexicalCte = sprintf(
				'lexical_candidates AS ('.
				'SELECT indexed.object_type, indexed.object_id, indexed.data, '.
				'ts_rank(indexed.search_vector, %s) AS lex_score, '.
				'ROW_NUMBER() OVER (ORDER BY ts_rank(indexed.search_vector, %s) DESC, indexed.object_id ASC) AS lex_rank%s '.
				'FROM %s indexed WHERE indexed.search_vector @@ %s%s '.
				'ORDER BY lex_score DESC, indexed.object_id ASC LIMIT :candidate_limit'.
				')',
				$tsQueryExpr,
				$tsQueryExpr,
				$headlineSelect,
				$indexTable,
				$tsQueryExpr,
				$securityAndFilter,
			);

			$headlineFused = $params->highlight ? ', COALESCE(l.headline, s.headline) AS headline' : '';
			$sql = sprintf(
				'WITH %s, %s '.
				'SELECT COALESCE(l.object_type, s.object_type) AS object_type, '.
				'COALESCE(l.object_id, s.object_id) AS object_id, '.
				'COALESCE(l.data, s.data) AS data, '.
				'(COALESCE(CAST(:lex_weight AS double precision) / (:rrf_k + l.lex_rank)::double precision, 0.0) + COALESCE(CAST(:sem_weight AS double precision) / (:rrf_k + s.sem_rank)::double precision, 0.0)) AS rrf_score, '.
				'l.lex_score, l.lex_rank, s.sem_score, s.sem_rank, '.
				'COUNT(*) OVER() AS total_count%s '.
				'FROM lexical_candidates l '.
				'FULL OUTER JOIN semantic_candidates s ON lower(l.object_type) = lower(s.object_type) AND l.object_id = s.object_id '.
				'ORDER BY rrf_score DESC, COALESCE(l.object_id, s.object_id) ASC '.
				'LIMIT :limit OFFSET :offset',
				$lexicalCte,
				$semanticCte,
				$headlineFused,
			);
		}

		$startedTransaction = false;
		$savepointName = null;
		try {
			if ($connection->isTransactionActive()) {
				if ($connection->getDatabasePlatform()->supportsSavepoints()) {
					$savepointName = 'iikiti_hybrid_search_sp';
					$connection->createSavepoint($savepointName);
				}
			} else {
				$connection->beginTransaction();
				$startedTransaction = true;
			}
			$connection->executeStatement(sprintf('SET LOCAL hnsw.ef_search = %d', $efSearch));
			if ($capability->iterativeScanSupported) {
				$connection->executeStatement('SET LOCAL hnsw.iterative_scan = relaxed_order');
			}

			$rows = $connection->executeQuery(
				$sql,
				$boundParams,
				$this->sqlHelper->resolveParameterTypes($boundParams),
			)->fetchAllAssociative();

			if (null !== $savepointName) {
				$connection->releaseSavepoint($savepointName);
			} elseif ($startedTransaction && $connection->isTransactionActive()) {
				$connection->commit();
			}
		} catch (TableNotFoundException) {
			if (null !== $savepointName) {
				try {
					$connection->rollbackSavepoint($savepointName);
				} catch (\Throwable) {
				}
			} elseif ($startedTransaction && $connection->isTransactionActive()) {
				$connection->rollBack();
			}

			return new SearchResult(
				hits: [],
				total: 0,
				limit: $limit,
				offset: $offset,
				elapsedMs: (hrtime(true) - $startedAt) / 1_000_000,
				mode: $requestedMode,
			);
		} catch (\Throwable $exception) {
			if (null !== $savepointName) {
				try {
					$connection->rollbackSavepoint($savepointName);
				} catch (\Throwable) {
				}
			} elseif ($startedTransaction && $connection->isTransactionActive()) {
				try {
					$connection->rollBack();
				} catch (\Throwable) {
				}
			}
			$this->logger->warning('Hybrid pgvector query failed; degrading to lexical search: '.$exception->getMessage(), [
				'index' => $index->getSlug(),
			]);

			return $this->degradeToLexical($index, $params, $query, 'Vector query failed.');
		}

		$hits = [];
		$total = 0;
		foreach ($rows as $row) {
			if (isset($row['total_count'])) {
				$total = (int) $row['total_count'];
			}
			$data = $this->sqlHelper->parseJsonb($row['data'] ?? null);
			if ($params->includeScoreDetails) {
				$data['_scores'] = [
					'rrf' => round((float) $row['rrf_score'], 6),
					'lexicalScore' => null !== $row['lex_score'] ? round((float) $row['lex_score'], 6) : null,
					'lexicalRank' => null !== $row['lex_rank'] ? (int) $row['lex_rank'] : null,
					'semanticScore' => null !== $row['sem_score'] ? round((float) $row['sem_score'], 6) : null,
					'semanticRank' => null !== $row['sem_rank'] ? (int) $row['sem_rank'] : null,
				];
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
				rank: (float) $row['rrf_score'],
				data: $data,
				highlights: $highlights,
			);
		}

		return new SearchResult(
			hits: $hits,
			total: [] === $rows ? 0 : ($total > 0 ? $total : count($hits)),
			limit: $limit,
			offset: $offset,
			elapsedMs: (hrtime(true) - $startedAt) / 1_000_000,
			mode: $requestedMode,
			degraded: false,
		);
	}

	private function degradeToLexical(SearchIndex $index, SearchParams $params, string $query, string $reason): SearchResult
	{
		$lexicalResult = $this->lexicalEngine->search($index, $params, $query);

		return new SearchResult(
			hits: $lexicalResult->hits,
			total: $lexicalResult->total,
			limit: $lexicalResult->limit,
			offset: $lexicalResult->offset,
			facets: $lexicalResult->facets,
			elapsedMs: $lexicalResult->elapsedMs,
			mode: SearchParams::MODE_LEXICAL,
			degraded: true,
			degradedReason: $reason,
		);
	}
}
