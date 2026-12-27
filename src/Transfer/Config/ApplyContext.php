<?php

declare(strict_types=1);

namespace iikiti\CMS\Transfer\Config;

/**
 * Execution context passed to `ConfigCodecInterface::apply()` and `::delete()`.
 */
final readonly class ApplyContext
{
	/**
	 * @param array<string, int> $siteIdByUuid map of lowercase site UUID => local numeric site_id
	 */
	public function __construct(
		public bool $dryRun = true,
		public bool $allowDelete = false,
		public bool $allowBreaking = false,
		public string $actorId = 'system',
		public string $sourceLabel = 'git',
		public array $siteIdByUuid = [],
		public bool $publishOnSync = false,
	) {
	}

	public function resolveSiteId(string $siteKey): ?int
	{
		if (ConfigRef::GLOBAL_SITE_KEY === $siteKey) {
			return 0;
		}

		return $this->siteIdByUuid[strtolower($siteKey)] ?? null;
	}
}
