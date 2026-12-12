<?php

declare(strict_types=1);

namespace iikiti\CMS\Privacy;

final readonly class RetentionPruneResult
{
	/**
	 * @param array<string, mixed> $details Zero-PII aggregate counts only
	 */
	public function __construct(
		public string $contributorKey,
		public string $pluginSlug,
		public string $categoryKey,
		public int $deletedCount = 0,
		public int $anonymizedCount = 0,
		public bool $dryRun = false,
		public array $details = [],
	) {
	}
}
