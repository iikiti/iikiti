<?php

declare(strict_types=1);

namespace iikiti\CMS\Event;

/**
 * Dispatched after a page (and optionally its descendants) commits updated
 * hierarchical URL paths in `page_route_paths`.
 */
final readonly class PagePathsChangedEvent
{
	/**
	 * @param list<array{pageId: int, oldPath: string, newPath: string}> $changes
	 */
	public function __construct(
		public int $siteId,
		public array $changes,
	) {
	}
}
