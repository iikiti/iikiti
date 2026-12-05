<?php

declare(strict_types=1);

namespace iikiti\CMS\ConnectedAccounts\Analytics;

use Symfony\Contracts\EventDispatcher\Event;

/**
 * Dispatched whenever a site's expected analytics events, dimensions, or metrics
 * are created, updated, or deleted so linked GA4/GTM accounts can be flagged
 * for immediate review and sync.
 */
final class AnalyticsSchemaChangedEvent extends Event
{
	public const NAME = 'iikiti.analytics.schema_changed';

	/**
	 * @param list<string> $changedEventNames
	 */
	public function __construct(
		public readonly int $siteId,
		public readonly string $source,
		public readonly string $reason,
		public readonly array $changedEventNames = [],
	) {
	}
}
