<?php

declare(strict_types=1);

namespace iikiti\CMS\Message;

/**
 * Asynchronous Messenger message dispatched on CMS writes or manual purges
 * to invalidate edge/CDN caches after database commit.
 */
final readonly class PurgeCacheTagsMessage
{
	/**
	 * @param list<string> $tags
	 * @param list<string> $urls
	 */
	public function __construct(
		public int $siteId,
		public array $tags = [],
		public array $urls = [],
		public bool $purgeAll = false,
		public bool $highPriority = false,
		public bool $fanOutAllSites = false,
	) {
	}
}
