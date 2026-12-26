<?php

declare(strict_types=1);

namespace iikiti\Extension\SemanticSearch\RelatedContent;

use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\RelatedContent\Contract\RelatedCandidate;
use iikiti\Extension\RelatedContent\Contract\RelatedCandidateRankerInterface;
use iikiti\Extension\RelatedContent\Contract\RelatedQuery;
use iikiti\Extension\SemanticSearch\Search\SimilarObjectsQuery;
use iikiti\Extension\SemanticSearch\Service\SemanticSearchConfig;
use iikiti\Extension\SemanticSearch\Service\SemanticSearchConfigResolver;
use iikiti\Extension\SemanticSearch\Service\VectorSchemaManager;

/**
 * Re-ranks a `goes_with` candidate pool (e.g. from taxonomy complement rules)
 * by cosine similarity to the source object's average embedding.
 */
final readonly class VectorCandidateRanker implements RelatedCandidateRankerInterface
{
	public function __construct(
		private SimilarObjectsQuery $similarObjectsQuery,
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
	public function rank(RelatedQuery $query, array $candidates): array
	{
		if (count($candidates) <= 1) {
			return $candidates;
		}

		$site = SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null;
		if (null === $site || !$this->activationChecker->isActiveForSite('iikiti-related-content', $site)) {
			return $candidates;
		}

		$application = $this->configResolver->resolveApplication();
		if (!$this->activationChecker->isActiveForApplication(SemanticSearchConfig::PLUGIN_SLUG, $application)) {
			return $candidates;
		}

		$config = $this->configResolver->resolveForApplication($application);
		if (!$config->isConfigured() || !$config->isEndpointAllowed()) {
			return $candidates;
		}

		$capability = $this->schemaManager->probeCapability();
		if (!$capability->schemaReady) {
			return $candidates;
		}

		$ids = array_map(static fn (RelatedCandidate $c): int => $c->objectId, $candidates);
		$scores = $this->similarObjectsQuery->scoreCandidates(
			'frontend',
			$config,
			$capability,
			$query->sourceObjectType,
			$query->sourceObjectId,
			$ids,
		);
		if ([] === $scores) {
			return $candidates;
		}

		$ranked = $candidates;
		usort($ranked, static function (RelatedCandidate $a, RelatedCandidate $b) use ($scores): int {
			$sa = $scores[$a->objectId] ?? -1.0;
			$sb = $scores[$b->objectId] ?? -1.0;

			return $sb <=> $sa;
		});

		return $ranked;
	}
}
