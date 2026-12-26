<?php

declare(strict_types=1);

namespace iikiti\Extension\RelatedContent\Contract;

/**
 * SPI for plugins contributing viewer-independent related or complementary candidates.
 * Implementations must never throw upward and must check activation for both their own
 * plugin and `iikiti-related-content` at runtime.
 *
 * Tagged via `RelatedContentBundle::build()` (`registerForAutoconfiguration`).
 */
interface RelatedItemsProviderInterface
{
	public function getKey(): string;

	/**
	 * @return list<RelationKind>
	 */
	public function getRelationKinds(): array;

	/**
	 * Higher priority runs earlier during tier merging.
	 */
	public function getPriority(): int;

	/**
	 * @return list<RelatedCandidate>
	 */
	public function findCandidates(RelatedQuery $query): array;
}
