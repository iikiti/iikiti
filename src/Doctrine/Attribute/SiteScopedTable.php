<?php

declare(strict_types=1);

namespace iikiti\CMS\Doctrine\Attribute;

/**
 * Marks a Doctrine entity as site-scoped so its physical table name is prefixed
 * with `site_{id}_` on isolated site runtimes and contains no `site_id` column.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final readonly class SiteScopedTable
{
	public function __construct(
		public string $baseName = '',
	) {
	}
}
