<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\Routing;

/**
 * Prevents user-authored page and custom content routes from shadowing core
 * application, admin, API, or asset prefixes.
 */
final class ReservedRoutePrefixRegistry
{
	/** @var list<string> */
	private const RESERVED_FIRST_SEGMENTS = [
		'admin',
		'api',
		'login',
		'logout',
		'register',
		'assets',
		'build',
		'_profiler',
		'_wdt',
		'_editor',
		'_preview',
		'_fragments',
		'_firewall',
		'admin-plugins',
		'plugin-assets',
		'mfa',
		'forms',
		'.well-known',
		'favicon.ico',
		'sitemap.xml',
		'robots.txt',
	];

	public function isReserved(string $path): bool
	{
		$normalized = strtolower(trim($path, " \t\n\r\0\x0B/"));
		if ('' === $normalized) {
			return true;
		}
		$first = explode('/', $normalized, 2)[0];

		return in_array($first, self::RESERVED_FIRST_SEGMENTS, true);
	}
}
