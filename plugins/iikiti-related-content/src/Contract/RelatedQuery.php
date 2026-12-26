<?php

declare(strict_types=1);

namespace iikiti\Extension\RelatedContent\Contract;

/**
 * Immutable viewer-independent query passed to RelatedItemsProviderInterface
 * and RelatedCandidateRankerInterface implementations.
 */
final readonly class RelatedQuery
{
	/**
	 * @param list<string> $allowedTypes Lowercase object type discriminators
	 */
	public function __construct(
		public int $siteId,
		public int $sourceObjectId,
		public string $sourceObjectType,
		public RelationKind $kind,
		public int $limit,
		public array $allowedTypes,
	) {
	}
}
