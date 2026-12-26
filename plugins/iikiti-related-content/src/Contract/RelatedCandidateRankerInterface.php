<?php

declare(strict_types=1);

namespace iikiti\Extension\RelatedContent\Contract;

/**
 * Optional SPI for re-ranking a provider's candidate pool (e.g. picking helmets
 * most similar to the current bike using vector embeddings).
 *
 * Tagged via `RelatedContentBundle::build()` (`registerForAutoconfiguration`).
 */
interface RelatedCandidateRankerInterface
{
	public function getKey(): string;

	/**
	 * @param list<RelatedCandidate> $candidates
	 *
	 * @return list<RelatedCandidate>
	 */
	public function rank(RelatedQuery $query, array $candidates): array;
}
