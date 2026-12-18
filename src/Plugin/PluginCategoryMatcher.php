<?php

declare(strict_types=1);

namespace iikiti\CMS\Plugin;

/**
 * Pure, stateless matcher for hierarchical plugin primary and secondary categories.
 *
 * Conflict and overlap detection uses strict exact matching (skipping self by slug).
 * Category lookups support both exact matching and segment-boundary prefix matching
 * (e.g. `security` matches `security.firewall`, but not `security-extra`).
 */
final class PluginCategoryMatcher
{
	public function matches(string $category, string $query, bool $includeSubcategories = false): bool
	{
		$normalizedCategory = strtolower(trim($category));
		$normalizedQuery = strtolower(trim($query));
		if ('' === $normalizedCategory || '' === $normalizedQuery) {
			return false;
		}

		if ($normalizedCategory === $normalizedQuery) {
			return true;
		}

		return $includeSubcategories && str_starts_with($normalizedCategory, $normalizedQuery.'.');
	}

	/**
	 * Find an exact primary-category collision against another plugin.
	 *
	 * @param iterable<PluginManifest> $others
	 */
	public function findPrimaryConflict(PluginManifest $candidate, iterable $others): ?PluginCategoryOverlap
	{
		$candidatePrimary = strtolower(trim($candidate->primaryCategory));
		if ('' === $candidatePrimary) {
			return null;
		}

		foreach ($others as $other) {
			if ($candidate->slug === $other->slug) {
				continue;
			}
			if (strtolower(trim($other->primaryCategory)) === $candidatePrimary) {
				return new PluginCategoryOverlap(
					pluginSlug: $other->slug,
					pluginName: $other->name,
					category: $candidatePrimary,
					candidateRole: PluginCategoryOverlap::ROLE_PRIMARY,
					existingRole: PluginCategoryOverlap::ROLE_PRIMARY,
				);
			}
		}

		return null;
	}

	/**
	 * Find all exact overlaps involving at least one secondary category
	 * (secondary↔secondary, secondary↔primary, and primary↔secondary).
	 *
	 * @param iterable<PluginManifest> $others
	 *
	 * @return list<PluginCategoryOverlap>
	 */
	public function findSecondaryOverlaps(PluginManifest $candidate, iterable $others): array
	{
		$candidatePrimary = strtolower(trim($candidate->primaryCategory));
		$candidateSecondary = array_map(
			static fn (string $cat): string => strtolower(trim($cat)),
			$candidate->secondaryCategories,
		);

		$overlaps = [];
		foreach ($others as $other) {
			if ($candidate->slug === $other->slug) {
				continue;
			}

			$otherPrimary = strtolower(trim($other->primaryCategory));
			$otherSecondary = array_map(
				static fn (string $cat): string => strtolower(trim($cat)),
				$other->secondaryCategories,
			);

			foreach (array_intersect($candidateSecondary, $otherSecondary) as $category) {
				if ('' === $category) {
					continue;
				}
				$key = $other->slug.'|'.$category.'|secondary|secondary';
				$overlaps[$key] = new PluginCategoryOverlap(
					pluginSlug: $other->slug,
					pluginName: $other->name,
					category: $category,
					candidateRole: PluginCategoryOverlap::ROLE_SECONDARY,
					existingRole: PluginCategoryOverlap::ROLE_SECONDARY,
				);
			}

			if ('' !== $otherPrimary && in_array($otherPrimary, $candidateSecondary, true)) {
				$key = $other->slug.'|'.$otherPrimary.'|secondary|primary';
				$overlaps[$key] = new PluginCategoryOverlap(
					pluginSlug: $other->slug,
					pluginName: $other->name,
					category: $otherPrimary,
					candidateRole: PluginCategoryOverlap::ROLE_SECONDARY,
					existingRole: PluginCategoryOverlap::ROLE_PRIMARY,
				);
			}

			if ('' !== $candidatePrimary && in_array($candidatePrimary, $otherSecondary, true)) {
				$key = $other->slug.'|'.$candidatePrimary.'|primary|secondary';
				$overlaps[$key] = new PluginCategoryOverlap(
					pluginSlug: $other->slug,
					pluginName: $other->name,
					category: $candidatePrimary,
					candidateRole: PluginCategoryOverlap::ROLE_PRIMARY,
					existingRole: PluginCategoryOverlap::ROLE_SECONDARY,
				);
			}
		}

		ksort($overlaps);

		return array_values($overlaps);
	}

	/**
	 * Find plugins matching a category query (exact or segment-boundary prefix).
	 *
	 * @param iterable<PluginManifest> $plugins
	 *
	 * @return list<PluginManifest>
	 */
	public function findByCategory(
		iterable $plugins,
		string $category,
		bool $includeSubcategories = false,
		string $role = 'all',
	): array {
		if (!in_array($role, ['all', PluginCategoryOverlap::ROLE_PRIMARY, PluginCategoryOverlap::ROLE_SECONDARY], true)) {
			throw new \InvalidArgumentException(sprintf('Invalid category role "%s". Expected "all", "primary", or "secondary".', $role));
		}

		$matched = [];
		foreach ($plugins as $plugin) {
			$isMatch = false;
			if ('all' === $role || PluginCategoryOverlap::ROLE_PRIMARY === $role) {
				if ($this->matches($plugin->primaryCategory, $category, $includeSubcategories)) {
					$isMatch = true;
				}
			}
			if (!$isMatch && ('all' === $role || PluginCategoryOverlap::ROLE_SECONDARY === $role)) {
				foreach ($plugin->secondaryCategories as $secondary) {
					if ($this->matches($secondary, $category, $includeSubcategories)) {
						$isMatch = true;
						break;
					}
				}
			}
			if ($isMatch) {
				$matched[$plugin->slug] = $plugin;
			}
		}

		ksort($matched);

		return array_values($matched);
	}
}
