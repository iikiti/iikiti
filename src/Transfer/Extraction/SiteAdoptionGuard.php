<?php

declare(strict_types=1);

namespace iikiti\CMS\Transfer\Extraction;

/**
 * Fail-closed precondition validator run before `iikiti:site:adopt` writes any
 * rows to a new standalone installation.
 */
final class SiteAdoptionGuard
{
	/**
	 * @param list<string> $bundlePlugins
	 * @param list<string> $installedPlugins
	 * @param list<string> $skipPlugins
	 *
	 * @return list<string> violation messages (empty when safe to adopt)
	 */
	public function checkPreconditions(
		int $existingSiteCount,
		int $existingContentCount,
		array $bundlePlugins,
		array $installedPlugins,
		array $skipPlugins = [],
		string $sourceSchemaVersion = '',
		string $targetSchemaVersion = '',
	): array {
		$violations = [];

		if ($existingSiteCount > 0 || $existingContentCount > 0) {
			$violations[] = sprintf(
				'Target install is not empty (%d existing site(s), %d existing content item(s)). Site adoption requires a fresh instance.',
				$existingSiteCount,
				$existingContentCount,
			);
		}

		$installedSet = array_fill_keys($installedPlugins, true);
		$skipSet = array_fill_keys($skipPlugins, true);
		$missing = [];
		foreach ($bundlePlugins as $slug) {
			if (!isset($installedSet[$slug]) && !isset($skipSet[$slug])) {
				$missing[] = $slug;
			}
		}
		if ([] !== $missing) {
			$violations[] = sprintf(
				'Missing required plugin(s) on target install: %s (install them or pass --skip-plugin).',
				implode(', ', $missing),
			);
		}

		if ('' !== $sourceSchemaVersion && '' !== $targetSchemaVersion && $sourceSchemaVersion !== $targetSchemaVersion) {
			$violations[] = sprintf(
				'Schema version mismatch: bundle=%s, target=%s.',
				$sourceSchemaVersion,
				$targetSchemaVersion,
			);
		}

		return $violations;
	}
}
