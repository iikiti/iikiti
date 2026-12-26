<?php

declare(strict_types=1);

namespace iikiti\Extension\SemanticSearch\MessageHandler;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Search\Entity\SearchIndex;
use iikiti\CMS\Search\Repository\SearchIndexRepository;
use iikiti\CMS\Service\DatabaseCacheManager;
use iikiti\Extension\RelatedContent\Cache\EmbeddingsGenerationMarker;
use iikiti\Extension\SemanticSearch\Embedding\EmbeddingProviderException;
use iikiti\Extension\SemanticSearch\Embedding\EmbeddingProviderRegistry;
use iikiti\Extension\SemanticSearch\Embedding\EmbeddingPurpose;
use iikiti\Extension\SemanticSearch\Indexing\SearchDocumentExtractor;
use iikiti\Extension\SemanticSearch\Indexing\TextChunker;
use iikiti\Extension\SemanticSearch\Message\EmbedSearchObject;
use iikiti\Extension\SemanticSearch\Service\SemanticSearchConfig;
use iikiti\Extension\SemanticSearch\Service\SemanticSearchConfigResolver;
use iikiti\Extension\SemanticSearch\Service\VectorSchemaManager;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Generates and stores idempotent pgvector chunk embeddings for a single
 * CMS object in a configured search index.
 */
#[AsMessageHandler]
final class EmbedSearchObjectHandler
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly SearchIndexRepository $indexRepository,
		private readonly SemanticSearchConfigResolver $configResolver,
		private readonly PluginActivationChecker $activationChecker,
		private readonly VectorSchemaManager $schemaManager,
		private readonly SearchDocumentExtractor $extractor,
		private readonly TextChunker $chunker,
		private readonly EmbeddingProviderRegistry $providerRegistry,
		private readonly LoggerInterface $logger = new NullLogger(),
		private readonly ?DatabaseCacheManager $cacheManager = null,
	) {
	}

	public function __invoke(EmbedSearchObject $message): void
	{
		$this->process($message);
	}

	/**
	 * @return 'embedded'|'unchanged'|'deleted'|'skipped'
	 */
	public function process(EmbedSearchObject $message): string
	{
		$application = $this->configResolver->resolveApplication();
		if (!$this->activationChecker->isActiveForApplication(SemanticSearchConfig::PLUGIN_SLUG, $application)) {
			return 'skipped';
		}

		$config = $this->configResolver->resolveForApplication($application);
		if (!$config->isConfigured() || !$config->isEndpointAllowed()) {
			return 'skipped';
		}

		if (!$this->schemaManager->probeCapability()->schemaReady) {
			return 'skipped';
		}

		$index = $this->indexRepository->findBySlug($message->indexSlug) ??
			$this->indexRepository->findOneBy(['slug' => $message->indexSlug, 'isEnabled' => true]);
		if (!$index instanceof SearchIndex || !$index->isEnabled()) {
			return 'skipped';
		}

		$normalizedType = strtolower(trim($message->objectType));
		if ('' === $normalizedType) {
			return 'skipped';
		}

		$text = $this->extractor->extract($index, $normalizedType, $message->objectId, $config->embedPrivateAssets);
		$chunks = $this->chunker->chunk(
			$text,
			$config->chunkMaxChars,
			$config->chunkOverlapChars,
			$config->maxChunksPerObject,
		);

		$connection = $this->entityManager->getConnection();
		$table = $this->schemaManager->getTableName();

		if ([] === $chunks) {
			$this->schemaManager->deleteObjectEmbeddings($message->indexSlug, $normalizedType, $message->objectId);
			$this->cacheManager?->bumpGeneration(EmbeddingsGenerationMarker::class);

			return 'deleted';
		}

		$contentHash = $this->chunker->computeContentHash($text, $config);
		if (!$message->force) {
			$existing = $connection->fetchAssociative(
				sprintf(
					'SELECT content_hash, COUNT(*) AS cnt FROM %s '.
					'WHERE index_slug = :slug AND lower(object_type) = :type AND object_id = :id '.
					'AND provider = :provider AND model = :model AND dimensions = :dimensions '.
					'GROUP BY content_hash LIMIT 1',
					$table,
				),
				[
					'slug' => $message->indexSlug,
					'type' => $normalizedType,
					'id' => $message->objectId,
					'provider' => $config->provider,
					'model' => $config->model,
					'dimensions' => $config->dimensions,
				],
			);

			if (is_array($existing) &&
				($existing['content_hash'] ?? '') === $contentHash &&
				(int) ($existing['cnt'] ?? 0) === count($chunks)
			) {
				return 'unchanged';
			}
		}

		$chunkTexts = array_map(static fn (array $c): string => $c['text'], $chunks);

		try {
			$provider = $this->providerRegistry->resolve($config->provider);
			$vectors = $provider->embedTexts($chunkTexts, $config, EmbeddingPurpose::Document);
		} catch (EmbeddingProviderException $exception) {
			if ($exception->retryable) {
				throw $exception;
			}
			$this->logger->error('Permanent embedding error; skipping object: '.$exception->getMessage(), [
				'index' => $message->indexSlug,
				'object_type' => $normalizedType,
				'object_id' => $message->objectId,
			]);

			return 'skipped';
		}

		if (count($vectors) !== count($chunks)) {
			$this->logger->error('Embedding provider returned unexpected chunk vector count.', [
				'expected' => count($chunks),
				'actual' => count($vectors),
			]);

			return 'skipped';
		}

		$connection->beginTransaction();
		try {
			foreach ($chunks as $idx => $chunk) {
				$vectorLiteral = $this->schemaManager->formatVectorLiteral($vectors[$idx], $config->dimensions);
				$connection->executeStatement(
					sprintf(
						'INSERT INTO %s (index_slug, object_type, object_id, chunk_index, provider, model, dimensions, content_hash, chunk_excerpt, embedding, updated_at) '.
						'VALUES (:slug, :type, :id, :chunk_index, :provider, :model, :dimensions, :content_hash, :excerpt, CAST(:embedding AS vector), NOW()) '.
						'ON CONFLICT (index_slug, object_type, object_id, chunk_index, provider, model, dimensions) '.
						'DO UPDATE SET content_hash = EXCLUDED.content_hash, chunk_excerpt = EXCLUDED.chunk_excerpt, embedding = EXCLUDED.embedding, updated_at = NOW()',
						$table,
					),
					[
						'slug' => $message->indexSlug,
						'type' => $normalizedType,
						'id' => $message->objectId,
						'chunk_index' => $chunk['index'],
						'provider' => $config->provider,
						'model' => $config->model,
						'dimensions' => $config->dimensions,
						'content_hash' => $contentHash,
						'excerpt' => $chunk['excerpt'],
						'embedding' => $vectorLiteral,
					],
				);
			}

			$connection->executeStatement(
				sprintf(
					'DELETE FROM %s WHERE index_slug = :slug AND lower(object_type) = :type AND object_id = :id '.
					'AND provider = :provider AND model = :model AND dimensions = :dimensions AND chunk_index >= :max_index',
					$table,
				),
				[
					'slug' => $message->indexSlug,
					'type' => $normalizedType,
					'id' => $message->objectId,
					'provider' => $config->provider,
					'model' => $config->model,
					'dimensions' => $config->dimensions,
					'max_index' => count($chunks),
				],
			);

			$connection->commit();
			$this->cacheManager?->bumpGeneration(EmbeddingsGenerationMarker::class);

			return 'embedded';
		} catch (\Throwable $exception) {
			if ($connection->isTransactionActive()) {
				$connection->rollBack();
			}
			throw $exception;
		}
	}
}
