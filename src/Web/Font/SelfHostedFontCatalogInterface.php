<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\Font;

use iikiti\CMS\Entity\Object\Site;

/**
 * Core SPI contract implemented by `iikiti-fonts` so core and sibling plugins
 * (e.g. `iikiti-design-tokens`) can discover managed self-hosted font families
 * without introducing a hard plugin-to-plugin dependency.
 */
interface SelfHostedFontCatalogInterface
{
	/**
	 * Returns all active self-hosted font families resolved for the given site
	 * (`global` -> `site_group` -> `site`).
	 *
	 * @return list<SelfHostedFontFamilySummary>
	 */
	public function listFamiliesForSite(?Site $site): array;

	/**
	 * Returns true if the given CSS font family name (case-insensitive) is
	 * actively managed by this catalog for the site.
	 */
	public function managesFamily(string $familyName, ?Site $site): bool;

	/**
	 * Returns a monotonically changing version string (e.g. cache generation)
	 * so downstream compilers like `DesignTokenAssetCompiler` invalidate cleanly.
	 */
	public function getCatalogVersion(): string;
}
