<?php

declare(strict_types=1);

namespace iikiti\Extension\SemanticSearch\Search;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Query\QueryBuilder as DbalQueryBuilder;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Search\Entity\SearchIndex;
use iikiti\CMS\Search\Service\SearchParams;
use iikiti\CMS\Search\Service\SearchResult;
use iikiti\CMS\Search\Strategy\ContextAwareAutocompleteInterface;
use iikiti\CMS\Search\Strategy\PostgreSQL\PostgreSQLSearchEngine;
use iikiti\CMS\Search\Strategy\SearchEngineInterface;
use iikiti\Extension\SemanticSearch\Message\BackfillSearchEmbeddings;
use iikiti\Extension\SemanticSearch\Message\EmbedSearchObject;
use iikiti\Extension\SemanticSearch\Service\SemanticSearchConfig;
use iikiti\Extension\SemanticSearch\Service\SemanticSearchConfigResolver;
use iikiti\Extension\SemanticSearch\Service\VectorSchemaManager;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Search engine adapter combining PostgreSQL `tsvector` full-text search
 * with `pgvector` semantic retrieval via Reciprocal Rank Fusion (RRF).
 */
final class HybridPostgreSQLSearchEngine implements SearchEngineInterface, ContextAwareAutocompleteInterface
{
	public const ENGINE_NAME = 'postgresql_hybrid';

	public function __construct(
		private readonly PostgreSQLSearchEngine $lexicalEngine,
		private readonly HybridSearchExecutor $executor,
		private readonly VectorSchemaManager $schemaManager,
		private readonly SemanticSearchConfigResolver $configResolver,
		private readonly PluginActivationChecker $activationChecker,
		private readonly ?MessageBusInterface $messageBus = null,
	) {
	}

	public function getName(): string
	{
		return self::ENGINE_NAME;
	}

	public function getLabel(): string
	{
		return 'PostgreSQL Hybrid (FTS + pgvector)';
	}

	public function supportsPlatform(AbstractPlatform $platform): bool
	{
		return $this->lexicalEngine->supportsPlatform($platform);
	}

	public function getDefaultLanguage(): string
	{
		return $this->lexicalEngine->getDefaultLanguage();
	}

	public function getIndexTableName(SearchIndex $config): string
	{
		return $this->lexicalEngine->getIndexTableName($config);
	}

	public function createIndex(SearchIndex $config): void
	{
		$this->lexicalEngine->createIndex($config);

		$application = $this->configResolver->resolveApplication();
		if ($this->activationChecker->isActiveForApplication(SemanticSearchConfig::PLUGIN_SLUG, $application)) {
			$this->schemaManager->ensureSchema($this->configResolver->resolveForApplication($application));
		}
	}

	public function dropIndex(SearchIndex $config): void
	{
		$this->lexicalEngine->dropIndex($config);
		$this->schemaManager->deleteIndexEmbeddings($config->getSlug());
	}

	public function rebuildIndex(SearchIndex $config): void
	{
		$this->lexicalEngine->rebuildIndex($config);

		if ($this->shouldQueueEmbeddings()) {
			$this->messageBus?->dispatch(new BackfillSearchEmbeddings($config->getSlug()));
		}
	}

	public function reindexObject(SearchIndex $config, DbObject $object): void
	{
		$this->lexicalEngine->reindexObject($config, $object);

		$objectId = $object->getId();
		$objectType = $this->lexicalEngine->resolveObjectType($object);
		if (null !== $objectId && '' !== $objectType && $this->shouldQueueEmbeddings()) {
			$this->messageBus?->dispatch(new EmbedSearchObject($config->getSlug(), $objectType, $objectId));
		}
	}

	public function removeFromIndex(SearchIndex $config, DbObject $object): void
	{
		$this->lexicalEngine->removeFromIndex($config, $object);

		$objectId = $object->getId();
		$objectType = $this->lexicalEngine->resolveObjectType($object);
		if (null !== $objectId && '' !== $objectType) {
			$this->schemaManager->deleteObjectEmbeddings($config->getSlug(), $objectType, $objectId);
		}
	}

	public function removeFromIndexByIdentity(SearchIndex $config, string $objectType, int|string $objectId): void
	{
		$this->lexicalEngine->removeFromIndexByIdentity($config, $objectType, $objectId);

		$normalizedType = strtolower(trim($objectType));
		if ('' !== $normalizedType) {
			$this->schemaManager->deleteObjectEmbeddings($config->getSlug(), $normalizedType, $objectId);
		}
	}

	public function search(SearchIndex $config, SearchParams $params, string $query): SearchResult
	{
		return $this->executor->search($config, $params, $query);
	}

	public function autocomplete(SearchIndex $config, string $query, int $limit): array
	{
		return $this->lexicalEngine->autocomplete($config, $query, $limit);
	}

	public function autocompleteWithParams(SearchIndex $config, string $query, int $limit, SearchParams $params): array
	{
		return $this->lexicalEngine->autocompleteWithParams($config, $query, $limit, $params);
	}

	public function buildIndexColumns(SearchIndex $config): array
	{
		return $this->lexicalEngine->buildIndexColumns($config);
	}

	public function buildReindexQuery(SearchIndex $config): DbalQueryBuilder
	{
		return $this->lexicalEngine->buildReindexQuery($config);
	}

	private function shouldQueueEmbeddings(): bool
	{
		if (null === $this->messageBus) {
			return false;
		}

		$application = $this->configResolver->resolveApplication();
		if (!$this->activationChecker->isActiveForApplication(SemanticSearchConfig::PLUGIN_SLUG, $application)) {
			return false;
		}

		$config = $this->configResolver->resolveForApplication($application);

		return $config->isConfigured() && $this->schemaManager->probeCapability()->schemaReady;
	}
}
