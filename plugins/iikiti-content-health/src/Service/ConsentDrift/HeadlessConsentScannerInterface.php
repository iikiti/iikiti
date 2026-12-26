<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentHealth\Service\ConsentDrift;

use iikiti\CMS\Entity\Object\Site;

/**
 * Optional headless browser scanner hook for observing runtime cookies,
 * browser storage keys, and pre-consent network requests.
 */
interface HeadlessConsentScannerInterface
{
	public function isAvailable(): bool;

	/**
	 * @param list<string> $paths Relative page paths on the site (e.g. ["/", "/about"])
	 *
	 * @return list<array{
	 *     findingType: string,
	 *     identifier: string,
	 *     origin: ?string,
	 *     path: string,
	 *     signal: string
	 * }>
	 */
	public function scanPaths(Site $site, array $paths): array;
}
