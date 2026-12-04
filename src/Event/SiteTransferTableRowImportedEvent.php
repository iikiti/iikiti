<?php

declare(strict_types=1);

namespace iikiti\CMS\Event;

/**
 * Dispatched after Site Transfer imports a row into a registered non-DbObject table,
 * allowing owning plugins to invalidate caches.
 */
final readonly class SiteTransferTableRowImportedEvent
{
	public function __construct(
		public string $tableName,
		public int $targetSiteId,
	) {
	}
}
