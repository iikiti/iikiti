<?php

declare(strict_types=1);

namespace iikiti\Extension\Pwa\Cache;

/**
 * Pure value-object catalog of built-in offline caching presets.
 *
 * Uses the same content-hash regex as `public/.htaccess` so un-hashed
 * `/build/` files (favicon, entrypoints.json, manifest.json, importmap.json)
 * are never cached with `cache_first`.
 */
final class CachingPresetCatalog
{
	public const string PRESET_OFF = 'off';
	public const string PRESET_STATIC_SITE = 'static_site';
	public const string PRESET_DOCS_PORTAL = 'docs_portal';
	public const string PRESET_CUSTOM = 'custom';

	public const string STRATEGY_NETWORK_FIRST = 'network_first';
	public const string STRATEGY_STALE_WHILE_REVALIDATE = 'stale_while_revalidate';
	public const string STRATEGY_CACHE_FIRST = 'cache_first';

	/** Mirrors content-hashed immutable asset rules in public/.htaccess. */
	public const string HASHED_BUILD_ASSET_REGEX = '^/build/.*\\.[0-9a-f]{8,16}\\.(js|mjs|css|woff2?|svg|png|jpe?g|webp|avif)$';

	/** @var list<string> */
	public const array VALID_PRESETS = [
		self::PRESET_OFF,
		self::PRESET_STATIC_SITE,
		self::PRESET_DOCS_PORTAL,
		self::PRESET_CUSTOM,
	];

	/** @var list<string> */
	public const array VALID_STRATEGIES = [
		self::STRATEGY_NETWORK_FIRST,
		self::STRATEGY_STALE_WHILE_REVALIDATE,
		self::STRATEGY_CACHE_FIRST,
	];

	/**
	 * @param list<array{pathPrefix?: string, pathPattern?: string, strategy: string, maxEntries: int, maxAgeSeconds: int}> $customRules
	 *
	 * @return list<array{pathPrefix?: string, pathPattern?: string, strategy: string, maxEntries: int, maxAgeSeconds: int}>
	 */
	public static function resolveRules(string $preset, array $customRules = []): array
	{
		return match ($preset) {
			self::PRESET_STATIC_SITE => [
				[
					'pathPattern' => self::HASHED_BUILD_ASSET_REGEX,
					'strategy' => self::STRATEGY_CACHE_FIRST,
					'maxEntries' => 150,
					'maxAgeSeconds' => 2_592_000,
				],
				[
					'pathPrefix' => '/assets/',
					'strategy' => self::STRATEGY_STALE_WHILE_REVALIDATE,
					'maxEntries' => 100,
					'maxAgeSeconds' => 86_400,
				],
				[
					'pathPrefix' => '/',
					'strategy' => self::STRATEGY_NETWORK_FIRST,
					'maxEntries' => 50,
					'maxAgeSeconds' => 86_400,
				],
			],
			self::PRESET_DOCS_PORTAL => [
				[
					'pathPattern' => self::HASHED_BUILD_ASSET_REGEX,
					'strategy' => self::STRATEGY_CACHE_FIRST,
					'maxEntries' => 150,
					'maxAgeSeconds' => 2_592_000,
				],
				[
					'pathPrefix' => '/docs/',
					'strategy' => self::STRATEGY_STALE_WHILE_REVALIDATE,
					'maxEntries' => 150,
					'maxAgeSeconds' => 604_800,
				],
				[
					'pathPrefix' => '/assets/',
					'strategy' => self::STRATEGY_STALE_WHILE_REVALIDATE,
					'maxEntries' => 100,
					'maxAgeSeconds' => 86_400,
				],
				[
					'pathPrefix' => '/',
					'strategy' => self::STRATEGY_NETWORK_FIRST,
					'maxEntries' => 50,
					'maxAgeSeconds' => 86_400,
				],
			],
			self::PRESET_CUSTOM => self::sanitizeCustomRules($customRules),
			default => [],
		};
	}

	/**
	 * Projects custom rules strictly to safe keys (never forwarding arbitrary regex `pathPattern`).
	 *
	 * @param list<array<string, mixed>> $customRules
	 *
	 * @return list<array{pathPrefix: string, strategy: string, maxEntries: int, maxAgeSeconds: int}>
	 */
	public static function sanitizeCustomRules(array $customRules): array
	{
		$out = [];
		foreach ($customRules as $rule) {
			if (!is_string($rule['pathPrefix'] ?? null) || !is_string($rule['strategy'] ?? null)) {
				continue;
			}
			if (!in_array($rule['strategy'], self::VALID_STRATEGIES, true)) {
				continue;
			}
			$out[] = [
				'pathPrefix' => $rule['pathPrefix'],
				'strategy' => $rule['strategy'],
				'maxEntries' => max(1, min(200, (int) ($rule['maxEntries'] ?? 50))),
				'maxAgeSeconds' => max(60, min(31_536_000, (int) ($rule['maxAgeSeconds'] ?? 86_400))),
			];
		}

		return $out;
	}

	public static function isUnHashedBuildPath(string $pathPrefix): bool
	{
		$normalized = '/'.ltrim(trim($pathPrefix), '/');
		if (!str_starts_with($normalized, '/build')) {
			return false;
		}

		// Bare /build or /build/ or any un-hashed JSON/favicon file under /build/
		if ('/build' === $normalized || '/build/' === $normalized) {
			return true;
		}

		foreach (['entrypoints.json', 'manifest.json', 'importmap.json', 'favicon.png', 'favicon.ico'] as $forbidden) {
			if (str_contains($normalized, $forbidden)) {
				return true;
			}
		}

		return 1 !== preg_match('#^/build/.*\.[0-9a-f]{8,16}\.(js|mjs|css|woff2?|svg|png|jpe?g|webp|avif)$#i', $normalized);
	}
}
