<?php

declare(strict_types=1);

namespace iikiti\Extension\SemanticSearch\Service;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Query\Table\TableRegistry;
use iikiti\CMS\Search\Strategy\PostgreSQL\PostgreSQLSearchSqlHelper;
use iikiti\CMS\Service\DatabaseCacheManager;
use iikiti\Extension\RelatedContent\Cache\EmbeddingsGenerationMarker;
use iikiti\Extension\SemanticSearch\Table\SemanticSearchTableProvider;

/**
 * Probes PostgreSQL `pgvector` capabilities and manages the sidecar
 * `search_embeddings` table and partial HNSW/halfvec expression indexes.
 */
final class VectorSchemaManager
{
	public const TABLE_NAME = 'search_embeddings';

	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly DatabaseTableNameResolver $tableNames,
		private readonly PostgreSQLSearchSqlHelper $sqlHelper = new PostgreSQLSearchSqlHelper(),
		private readonly ?TableRegistry $tableRegistry = null,
		private readonly ?DatabaseCacheManager $cacheManager = null,
	) {
	}

	public function getTableName(): string
	{
		$schema = $this->tableNames->getSchema();
		if ('' === trim($schema)) {
			return self::TABLE_NAME;
		}

		return $this->sqlHelper->resolveSchemaPrefix($schema).self::TABLE_NAME;
	}

	public function probeCapability(): VectorCapabilityStatus
	{
		$connection = $this->entityManager->getConnection();
		$availableVersion = null;
		$installedVersion = null;

		try {
			$avail = $connection->fetchAssociative(
				"SELECT default_version, installed_version FROM pg_available_extensions WHERE name = 'vector'",
			);
			if (is_array($avail)) {
				$availableVersion = isset($avail['default_version']) ? (string) $avail['default_version'] : null;
				$installedVersion = isset($avail['installed_version']) && '' !== (string) $avail['installed_version'] ?
					(string) $avail['installed_version'] :
					null;
			}

			if (null === $installedVersion) {
				$ext = $connection->fetchOne("SELECT extversion FROM pg_extension WHERE extname = 'vector'");
				if (is_string($ext) && '' !== $ext) {
					$installedVersion = $ext;
				}
			}
		} catch (\Throwable $exception) {
			return new VectorCapabilityStatus(
				available: false,
				installed: false,
				availableVersion: null,
				installedVersion: null,
				schemaReady: false,
				halfvecSupported: false,
				iterativeScanSupported: false,
				message: sprintf('Could not inspect pgvector extension state: %s', $exception->getMessage()),
			);
		}

		$available = null !== $availableVersion || null !== $installedVersion;
		$installed = null !== $installedVersion;
		$schemaReady = $installed && $this->sqlHelper->tableExists($connection, $this->getTableName());
		$halfvecSupported = $installed && version_compare($installedVersion, '0.7.0', '>=');
		$iterativeScanSupported = $installed && version_compare($installedVersion, '0.8.0', '>=');

		$message = match (true) {
			!$available => 'pgvector extension is not installed on the PostgreSQL server; searches automatically fall back to lexical FTS.',
			!$installed => 'pgvector is available on PostgreSQL but not yet enabled in this database. Run embeddings:init to enable it.',
			!$schemaReady => 'pgvector is enabled, but the search_embeddings table has not been created yet. Run embeddings:init.',
			default => sprintf('pgvector %s is active and search_embeddings is ready.', $installedVersion),
		};

		return new VectorCapabilityStatus(
			available: $available,
			installed: $installed,
			availableVersion: $availableVersion,
			installedVersion: $installedVersion,
			schemaReady: $schemaReady,
			halfvecSupported: $halfvecSupported,
			iterativeScanSupported: $iterativeScanSupported,
			message: $message,
		);
	}

	public function ensureSchema(SemanticSearchConfig $config): VectorCapabilityStatus
	{
		$status = $this->probeCapability();
		if (!$status->available) {
			return $status;
		}

		$connection = $this->entityManager->getConnection();
		if (!$status->installed) {
			try {
				$connection->executeStatement('CREATE EXTENSION IF NOT EXISTS vector');
			} catch (\Throwable $exception) {
				return new VectorCapabilityStatus(
					available: true,
					installed: false,
					availableVersion: $status->availableVersion,
					installedVersion: null,
					schemaReady: false,
					halfvecSupported: false,
					iterativeScanSupported: false,
					message: sprintf('Failed to enable pgvector extension (requires extension privileges): %s', $exception->getMessage()),
				);
			}
			$status = $this->probeCapability();
			if (!$status->installed) {
				return $status;
			}
		}

		$table = $this->getTableName();
		$connection->executeStatement(sprintf(
			'CREATE TABLE IF NOT EXISTS %s ('.
			'index_slug VARCHAR(128) NOT NULL, '.
			'object_type VARCHAR(64) NOT NULL, '.
			'object_id BIGINT NOT NULL, '.
			'chunk_index INTEGER NOT NULL DEFAULT 0, '.
			'provider VARCHAR(32) NOT NULL, '.
			'model VARCHAR(128) NOT NULL, '.
			'dimensions INTEGER NOT NULL, '.
			'content_hash CHAR(64) NOT NULL, '.
			'chunk_excerpt VARCHAR(300) NOT NULL DEFAULT \'\', '.
			'embedding vector NOT NULL, '.
			'updated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL DEFAULT NOW(), '.
			'PRIMARY KEY (index_slug, object_type, object_id, chunk_index, provider, model, dimensions)'.
			')',
			$table,
		));

		$connection->executeStatement(sprintf(
			'CREATE INDEX IF NOT EXISTS idx_sem_emb_lookup ON %s (index_slug, provider, model, dimensions, object_type, object_id)',
			$table,
		));
		$this->tableRegistry?->registerRuntime(SemanticSearchTableProvider::embeddingsDefinition());
		$connection->executeStatement(sprintf(
			'CREATE INDEX IF NOT EXISTS idx_sem_emb_object ON %s (object_type, object_id)',
			$table,
		));

		$this->ensurePartialHnswIndex($connection, $table, $config, $status);

		return $this->probeCapability();
	}

	/**
	 * Resolve the exact pgvector cast type used by both partial HNSW DDL and
	 * search query ORDER BY clauses so PostgreSQL's planner can always use the index.
	 */
	public function vectorCastType(int $dimensions, VectorCapabilityStatus $status): ?string
	{
		if ($dimensions <= 2000) {
			return sprintf('vector(%d)', $dimensions);
		}
		if ($dimensions <= 4000 && $status->halfvecSupported) {
			return sprintf('halfvec(%d)', $dimensions);
		}

		return null;
	}

	/**
	 * Format and validate a float embedding vector as a pgvector literal (`[f1,f2,...]`).
	 *
	 * @param list<float> $vector
	 */
	public function formatVectorLiteral(array $vector, int $expectedDimensions): string
	{
		if (count($vector) !== $expectedDimensions) {
			throw new \InvalidArgumentException(sprintf('Expected %d vector dimensions, got %d.', $expectedDimensions, count($vector)));
		}

		$parts = [];
		$normSquared = 0.0;
		foreach ($vector as $value) {
			if (!is_finite($value)) {
				throw new \InvalidArgumentException('Embedding vector contains non-finite values.');
			}
			$normSquared += $value * $value;
			$parts[] = sprintf('%.8F', $value);
		}

		if ($normSquared <= 0.0) {
			throw new \InvalidArgumentException('Embedding vector cannot be zero-norm.');
		}

		return '['.implode(',', $parts).']';
	}

	public function deleteObjectEmbeddings(string $indexSlug, string $objectType, int|string $objectId): void
	{
		$connection = $this->entityManager->getConnection();
		$table = $this->getTableName();
		if (!$this->sqlHelper->tableExists($connection, $table)) {
			return;
		}

		$deleted = (int) $connection->executeStatement(
			sprintf('DELETE FROM %s WHERE index_slug = :slug AND lower(object_type) = lower(:type) AND object_id = :id', $table),
			[
				'slug' => $indexSlug,
				'type' => $objectType,
				'id' => $objectId,
			],
		);
		if ($deleted > 0) {
			$this->cacheManager?->bumpGeneration(EmbeddingsGenerationMarker::class);
		}
	}

	public function deleteIndexEmbeddings(string $indexSlug): void
	{
		$connection = $this->entityManager->getConnection();
		$table = $this->getTableName();
		if (!$this->sqlHelper->tableExists($connection, $table)) {
			return;
		}

		$deleted = (int) $connection->executeStatement(
			sprintf('DELETE FROM %s WHERE index_slug = :slug', $table),
			['slug' => $indexSlug],
		);
		if ($deleted > 0) {
			$this->cacheManager?->bumpGeneration(EmbeddingsGenerationMarker::class);
		}
	}

	/**
	 * @return array{indexedObjects:int,embeddedObjects:int,chunkCount:int}
	 */
	public function getIndexCoverage(string $indexSlug, SemanticSearchConfig $config): array
	{
		$connection = $this->entityManager->getConnection();
		$prefix = $this->sqlHelper->resolveSchemaPrefix($this->tableNames->getSchema());
		$searchTable = $prefix.'search_'.$this->sqlHelper->sanitizeIdentifier($indexSlug);
		$embTable = $this->getTableName();

		$indexedObjects = 0;
		if ($this->sqlHelper->tableExists($connection, $searchTable)) {
			$indexedObjects = (int) $connection->fetchOne(sprintf('SELECT COUNT(*) FROM %s', $searchTable));
		}

		$embeddedObjects = 0;
		$chunkCount = 0;
		if ($this->sqlHelper->tableExists($connection, $embTable)) {
			$row = $connection->fetchAssociative(
				sprintf(
					'SELECT COUNT(DISTINCT (object_type, object_id)) AS obj_count, COUNT(*) AS chunk_count '.
					'FROM %s WHERE index_slug = :slug AND provider = :provider AND model = :model AND dimensions = :dimensions',
					$embTable,
				),
				[
					'slug' => $indexSlug,
					'provider' => $config->provider,
					'model' => $config->model,
					'dimensions' => $config->dimensions,
				],
			);
			if (is_array($row)) {
				$embeddedObjects = (int) ($row['obj_count'] ?? 0);
				$chunkCount = (int) ($row['chunk_count'] ?? 0);
			}
		}

		return [
			'indexedObjects' => $indexedObjects,
			'embeddedObjects' => $embeddedObjects,
			'chunkCount' => $chunkCount,
		];
	}

	private function ensurePartialHnswIndex(
		Connection $connection,
		string $table,
		SemanticSearchConfig $config,
		VectorCapabilityStatus $status,
	): void {
		$castType = $this->vectorCastType($config->dimensions, $status);
		if (null === $castType) {
			return;
		}

		$ops = str_starts_with($castType, 'halfvec(') ? 'halfvec_cosine_ops' : 'vector_cosine_ops';
		$keyHash = substr(hash('sha256', $config->provider.'|'.$config->model.'|'.$config->dimensions), 0, 12);
		$indexName = 'idx_sem_emb_hnsw_'.$keyHash;

		$connection->executeStatement(sprintf(
			'CREATE INDEX IF NOT EXISTS %s ON %s USING hnsw (((embedding::%s)) %s) WHERE provider = %s AND model = %s AND dimensions = %d',
			$indexName,
			$table,
			$castType,
			$ops,
			$connection->quote($config->provider),
			$connection->quote($config->model),
			$config->dimensions,
		));
	}
}
