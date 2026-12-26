<?php

declare(strict_types=1);

namespace iikiti\CMS\Consent;

use iikiti\CMS\Url\UriHelper;

/**
 * Immutable merged snapshot of declared cookies, browser storage keys, and
 * allowed third-party origins for a specific site.
 */
final readonly class ConsentBaselineSnapshot
{
	/**
	 * @param list<string>                                                         $cookiePatterns
	 * @param list<array{storage: string, pattern: string}>                        $storageKeyPatterns
	 * @param list<string>                                                         $allowedOrigins
	 * @param list<string>                                                         $scriptPatterns
	 * @param list<string>                                                         $embedPatterns
	 * @param array<string, array{name: string, category: string, source: string}> $services
	 */
	public function __construct(
		public array $cookiePatterns = [],
		public array $storageKeyPatterns = [],
		public array $allowedOrigins = [],
		public array $scriptPatterns = [],
		public array $embedPatterns = [],
		public array $services = [],
	) {
	}

	public static function empty(): self
	{
		return new self();
	}

	public function merge(self $other): self
	{
		$storage = [];
		$seenStorage = [];
		foreach ([...$this->storageKeyPatterns, ...$other->storageKeyPatterns] as $entry) {
			$key = strtolower($entry['storage']).'|'.$entry['pattern'];
			if (!isset($seenStorage[$key])) {
				$seenStorage[$key] = true;
				$storage[] = [
					'storage' => strtolower($entry['storage']),
					'pattern' => $entry['pattern'],
				];
			}
		}

		return new self(
			cookiePatterns: array_values(array_unique([...$this->cookiePatterns, ...$other->cookiePatterns])),
			storageKeyPatterns: $storage,
			allowedOrigins: array_values(array_unique(array_map('strtolower', [...$this->allowedOrigins, ...$other->allowedOrigins]))),
			scriptPatterns: array_values(array_unique([...$this->scriptPatterns, ...$other->scriptPatterns])),
			embedPatterns: array_values(array_unique([...$this->embedPatterns, ...$other->embedPatterns])),
			services: array_replace($this->services, $other->services),
		);
	}

	public function matchesCookie(string $cookieName): bool
	{
		$name = trim($cookieName);
		if ('' === $name) {
			return false;
		}

		foreach ($this->cookiePatterns as $pattern) {
			if (self::matchesWildcard($pattern, $name)) {
				return true;
			}
		}

		return false;
	}

	public function matchesStorageKey(string $storage, string $key): bool
	{
		$normalizedStorage = strtolower(trim($storage));
		$trimmedKey = trim($key);
		if ('' === $trimmedKey) {
			return false;
		}

		foreach ($this->storageKeyPatterns as $entry) {
			$entryStorage = strtolower($entry['storage']);
			if ('any' !== $entryStorage && $entryStorage !== $normalizedStorage) {
				continue;
			}
			if (self::matchesWildcard($entry['pattern'], $trimmedKey)) {
				return true;
			}
		}

		return false;
	}

	public function matchesOrigin(string $originOrUrl): bool
	{
		$candidate = strtolower(trim($originOrUrl));
		if ('' === $candidate) {
			return false;
		}

		$candidateHost = self::extractHost($candidate);
		foreach ($this->allowedOrigins as $allowed) {
			$pattern = strtolower(trim($allowed));
			if ('' === $pattern) {
				continue;
			}

			if ($pattern === $candidate) {
				return true;
			}

			$patternHost = self::extractHost($pattern);
			if ('' !== $candidateHost && '' !== $patternHost) {
				if ($patternHost === $candidateHost) {
					return true;
				}
				if (str_starts_with($patternHost, '*.')) {
					$suffix = substr($patternHost, 1); // ".example.com"
					if (str_ends_with($candidateHost, $suffix) && strlen($candidateHost) > strlen($suffix)) {
						return true;
					}
				} elseif (str_ends_with($candidateHost, '.'.$patternHost)) {
					// Declared service domains like "youtube.com" also cover subdomains like "www.youtube.com".
					return true;
				}
			}

			if (str_contains($pattern, '*') && self::matchesWildcard($pattern, $candidate)) {
				return true;
			}
		}

		return false;
	}

	public function matchesScriptUrl(string $url): bool
	{
		$candidate = trim($url);
		if ('' === $candidate) {
			return false;
		}

		if ($this->matchesOrigin($candidate)) {
			return true;
		}

		foreach ($this->scriptPatterns as $pattern) {
			if ('' !== $pattern && self::matchesWildcardOrSubstring($pattern, $candidate)) {
				return true;
			}
		}

		return false;
	}

	public function matchesEmbedUrl(string $url): bool
	{
		$candidate = trim($url);
		if ('' === $candidate) {
			return false;
		}

		if ($this->matchesOrigin($candidate)) {
			return true;
		}

		foreach ($this->embedPatterns as $pattern) {
			if ('' !== $pattern && self::matchesWildcardOrSubstring($pattern, $candidate)) {
				return true;
			}
		}

		return false;
	}

	public static function matchesWildcard(string $pattern, string $value): bool
	{
		if ($pattern === $value) {
			return true;
		}

		if (!str_contains($pattern, '*')) {
			return false;
		}

		$regex = '/^'.str_replace('\*', '.*', preg_quote($pattern, '/')).'$/iD';

		return 1 === preg_match($regex, $value);
	}

	private static function matchesWildcardOrSubstring(string $pattern, string $value): bool
	{
		if (str_contains($pattern, '*')) {
			$regex = '/'.str_replace('\*', '.*', preg_quote($pattern, '/')).'/i';

			return 1 === preg_match($regex, $value);
		}

		return str_contains(strtolower($value), strtolower($pattern));
	}

	private static function extractHost(string $originOrUrl): string
	{
		$value = trim($originOrUrl);
		if ('' === $value) {
			return '';
		}

		if (str_starts_with($value, '//')) {
			$value = 'https:'.$value;
		}

		if (str_contains($value, '://')) {
			$host = UriHelper::extractNormalizedHost($value);

			return null !== $host ? strtolower($host) : '';
		}

		// Bare host or host/path pattern (e.g. "www.googletagmanager.com" or "*.doubleclick.net").
		$hostPart = explode('/', $value, 2)[0];
		$hostPart = explode(':', $hostPart, 2)[0];

		return strtolower(trim($hostPart));
	}
}
