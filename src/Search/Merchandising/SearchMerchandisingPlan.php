<?php

declare(strict_types=1);

namespace iikiti\CMS\Search\Merchandising;

/**
 * Immutable execution plan computed at query time from active per-site
 * synonyms, typo overrides, merchandising rules, and scheduled banners.
 */
final readonly class SearchMerchandisingPlan
{
	/**
	 * @param list<array{from: string, to: string, synonymId: int}>                                         $appliedRewrites
	 * @param list<list<string>>                                                                            $synonymTokenGroups
	 * @param list<array{position: int, objectType: string, objectId: int, ruleId: int, rulePriority: int}> $pins
	 * @param list<array{objectType: string, objectId: int}>                                                $hiddenTargets
	 * @param array<string, float>                                                                          $boostMultipliers
	 * @param list<array<string, mixed>>                                                                    $banners
	 * @param list<array<string, mixed>>                                                                    $matchedRules
	 */
	public function __construct(
		public string $originalQuery,
		public string $effectiveQuery,
		public bool $queryRewritten = false,
		public array $appliedRewrites = [],
		public array $synonymTokenGroups = [],
		public string $semanticQuery = '',
		public array $pins = [],
		public array $hiddenTargets = [],
		public array $boostMultipliers = [],
		public array $banners = [],
		public array $matchedRules = [],
	) {
	}

	public function hasActiveEffects(): bool
	{
		return $this->queryRewritten ||
			[] !== $this->synonymTokenGroups ||
			[] !== $this->pins ||
			[] !== $this->hiddenTargets ||
			[] !== $this->boostMultipliers ||
			[] !== $this->banners;
	}
}
