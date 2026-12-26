<?php

declare(strict_types=1);

namespace iikiti\Extension\SemanticSearch\Search;

use Doctrine\DBAL\Connection;
use iikiti\Extension\SemanticSearch\Service\SemanticSearchConfig;
use iikiti\Extension\SemanticSearch\Service\VectorSchemaManager;

/**
 * Loads the centroid (AVG) vector literal for a source object from `search_embeddings`.
 *
 * Always executes as a standalone query (covered by `idx_sem_emb_lookup`) so the
 * subsequent nearest-neighbor query can bind the result as a literal parameter and
 * use the partial HNSW index.
 */
final readonly class SourceVectorLoader
{
	public function __construct(
		private Connection $connection,
		private VectorSchemaManager $schemaManager,
	) {
	}

	public function loadAverageVectorLiteral(
		string $indexSlug,
		string $objectType,
		int $objectId,
		SemanticSearchConfig $config,
	): ?string {
		if ($objectId <= 0 || '' === trim($objectType) || !$config->isConfigured()) {
			return null;
		}

		$embTable = $this->schemaManager->getTableName();
		$result = $this->connection->fetchOne(
			sprintf(
				'SELECT AVG(embedding)::text FROM %s '.
				'WHERE index_slug = :index_slug AND provider = :provider AND model = :model '.
				'AND dimensions = :dimensions AND lower(object_type) = lower(:object_type) AND object_id = :object_id',
				$embTable,
			),
			[
				'index_slug' => $indexSlug,
				'provider' => $config->provider,
				'model' => $config->model,
				'dimensions' => $config->dimensions,
				'object_type' => $objectType,
				'object_id' => $objectId,
			],
		);

		return is_string($result) && '' !== trim($result) ? trim($result) : null;
	}
}
