<?php

declare(strict_types=1);

namespace iikiti\CMS\Plugin;

use iikiti\CMS\Entity\Object\Site;

/**
 * Plugin-facing read API for discovering installed or site-active plugins by
 * primary/secondary category and inspecting potential category overlaps.
 */
final readonly class PluginCategoryRegistry
{
	public function __construct(
		private PluginActionRegistry $actionRegistry,
		private PluginCategoryMatcher $matcher,
		private ?PluginRegistry $pluginRegistry = null,
	) {
	}

	/**
	 * @return array<string, PluginManifest>
	 */
	public function getInstalledPlugins(): array
	{
		return $this->actionRegistry->getInstalledPlugins();
	}

	/**
	 * @return array<string, PluginManifest>
	 */
	public function getActivePluginsForSite(Site $site): array
	{
		$active = $this->actionRegistry->getActivePluginsForSite($site);
		if (null === $this->pluginRegistry) {
			return $active;
		}

		return array_filter(
			$active,
			fn (PluginManifest $manifest, string $slug): bool => $this->pluginRegistry->has($slug),
			ARRAY_FILTER_USE_BOTH,
		);
	}

	/**
	 * Find plugins declaring a category (primary, secondary, or both).
	 * Pass a site to restrict results to plugins active on that site.
	 *
	 * @return list<PluginManifest>
	 */
	public function findByCategory(
		string $category,
		?Site $site = null,
		bool $includeSubcategories = false,
		string $role = 'all',
	): array {
		$plugins = null === $site ? $this->getInstalledPlugins() : $this->getActivePluginsForSite($site);

		return $this->matcher->findByCategory($plugins, $category, $includeSubcategories, $role);
	}

	/**
	 * @return list<PluginManifest>
	 */
	public function findByPrimaryCategory(
		string $category,
		?Site $site = null,
		bool $includeSubcategories = false,
	): array {
		return $this->findByCategory($category, $site, $includeSubcategories, PluginCategoryOverlap::ROLE_PRIMARY);
	}

	/**
	 * @return list<PluginManifest>
	 */
	public function findBySecondaryCategory(
		string $category,
		?Site $site = null,
		bool $includeSubcategories = false,
	): array {
		return $this->findByCategory($category, $site, $includeSubcategories, PluginCategoryOverlap::ROLE_SECONDARY);
	}

	/**
	 * Find secondary-category overlaps (secondary↔secondary, primary↔secondary,
	 * or secondary↔primary) between a plugin and other installed (or site-active) plugins.
	 *
	 * @return list<PluginCategoryOverlap>
	 */
	public function findSecondaryOverlaps(string $pluginSlug, ?Site $site = null): array
	{
		$installed = $this->getInstalledPlugins();
		$candidate = $installed[$pluginSlug] ?? null;
		if (!$candidate instanceof PluginManifest) {
			throw new \InvalidArgumentException(sprintf('Plugin "%s" is not installed.', $pluginSlug));
		}

		$others = null === $site ? $installed : $this->getActivePluginsForSite($site);

		return $this->matcher->findSecondaryOverlaps($candidate, $others);
	}

	public function findPrimaryConflict(PluginManifest $candidate): ?PluginCategoryOverlap
	{
		return $this->matcher->findPrimaryConflict($candidate, $this->getInstalledPlugins());
	}
}
