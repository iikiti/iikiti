<?php

declare(strict_types=1);

namespace iikiti\Extension\SemanticSearch\RelatedContent;

use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Search\Entity\SearchIndex;
use iikiti\CMS\Search\Repository\SearchIndexRepository;
use iikiti\Extension\RelatedContent\Contract\RelatedCandidate;
use iikiti\Extension\RelatedContent\Contract\RelatedItemsProviderInterface;
use iikiti\Extension\RelatedContent\Contract\RelatedQuery;
use iikiti\Extension\RelatedContent\Contract\RelationKind;
use iikiti\Extension\SemanticSearch\Search\SimilarObjectsQuery;
use iikiti\Extension\SemanticSearch\Service\SemanticSearchConfig;
use iikiti\Extension\SemanticSearch\Service\SemanticSearchConfigResolver;
use iikiti\Extension\SemanticSearch\Service\VectorSchemaManager;

/**
 * Contributes pgvector cosine-similarity `related` candidates.
 * Returns `[]` cleanly when inactive, unconfigured, or source has no embeddings
 * (never falls back to lexical — foundation's SharedTermsFallbackProvider covers that).
 */
final readonly class VectorSimilarityProvider implements RelatedItemsProviderInterface
{
	public function __construct(
		private SimilarObjectsQuery $similarObjectsQuery,
		private SearchIndexRepository $indexRepository,
		private SemanticSearchConfigResolver $configResolver,
		private PluginActivationChecker $activationChecker,
		private VectorSchemaManager $schemaManager,
	) {
	}

	#[\Override]
	public function getKey(): string
	{
		return 'vector';
	}

	#[\Override]
	public function getRelationKinds(): array
	{
		return [RelationKind::Related];
	}

	#[\Override]
	public function getPriority(): int
	{
		return 50;
	}

	#[\Override]
	public function findCandidates(RelatedQuery $query): array
	{
		$site = SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null;
		if (null === $site || !$this->activationChecker->isActiveForSite('iikiti-related-content', $site)) {
			return [];
		}

		$application = $this->configResolver->resolveApplication();
		if (!$this->activationChecker->isActiveForApplication(SemanticSearchConfig::PLUGIN_SLUG, $application)) {
			return [];
		}

		$config = $this->configResolver->resolveForApplication($application);
		if (!$config->isConfigured() || !$config->isEndpointAllowed()) {
			return [];
		}

		$capability = $this->schemaManager->probeCapability();
		if (!$capability->schemaReady) {
			return [];
		}

		$index = $this->indexRepository->findBySlug('frontend')
			?? $this->indexRepository->findOneBy(['slug' => 'frontend', 'isEnabled' => true]);
		if (!$index instanceof SearchIndex || !$index->isEnabled()) {
			return [];
		}

		$hits = $this->similarObjectsQuery->findSimilar(
			index: $index,
			config: $config,
			capability: $capability,
			siteId: $query->siteId,
			sourceObjectType: $query->sourceObjectType,
			sourceObjectId: $query->sourceObjectId,
			limit: $query->limit,
			allowedTypes: $query->allowedTypes,
		);

		$candidates = [];
		foreach ($hits as $hit) {
			$candidates[] = new RelatedCandidate($hit['id'], $hit['type'], 'vector', $hit['score']);
		}

		return $candidates;
	}
}
