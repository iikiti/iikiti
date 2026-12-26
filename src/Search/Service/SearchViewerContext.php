<?php

declare(strict_types=1);

namespace iikiti\CMS\Search\Service;

use iikiti\CMS\Entity\Object\User;

/**
 * Resolved viewer and site-default access context for search and recommendation queries.
 */
final readonly class SearchViewerContext
{
	/**
	 * @param list<int> $groupIds
	 * @param list<int> $siteDefaultGroupIds
	 */
	public function __construct(
		public ?User $viewer,
		public bool $authenticated,
		public bool $isSiteAdmin,
		public array $groupIds,
		public string $siteDefaultAccessMode,
		public array $siteDefaultGroupIds,
	) {
	}
}
