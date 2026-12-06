<?php

declare(strict_types=1);

namespace iikiti\CMS\Url;

use Uri\Rfc3986\Uri;
use Uri\WhatWg\Url;
use Uri\WhatWg\UrlValidationErrorType;

/**
 * Centralized PHP 8.5 URI/URL parsing, validation, sanitization, and origin
 * helpers backed by {@see Url} (WHATWG) and {@see Uri} (RFC 3986).
 */
final class UriHelper
{
	private const string RELATIVE_BASE_HOST = 'example.invalid';
	private const string RELATIVE_BASE_URL = 'https://example.invalid';

	private function __construct()
	{
	}

	/**
	 * Parses and validates an absolute authority-based URL (e.g. http/https/ws/wss).
	 *
	 * @param list<string> $allowedSchemes
	 */
	#[\NoDiscard]
	public static function parseAbsoluteAuthorityUrl(
		string $rawUrl,
		array $allowedSchemes = ['http', 'https'],
		bool $allowCredentials = false,
		bool $allowQuery = true,
		bool $allowFragment = true,
		int $maxLength = 2048,
	): ?Url {
		if (1 === preg_match('/[\x00-\x1F\x7F]/', $rawUrl)) {
			return null;
		}

		$trimmed = trim($rawUrl, ' ');
		if ('' === $trimmed || strlen($trimmed) > $maxLength || str_contains($trimmed, ' ') || str_contains($trimmed, '\\')) {
			return null;
		}

		$errors = [];
		$url = Url::parse($trimmed, null, $errors);
		if (null === $url) {
			return null;
		}

		$normalizedSchemes = array_map('strtolower', $allowedSchemes);
		if (!in_array($url->getScheme(), $normalizedSchemes, true)) {
			return null;
		}

		if (!$allowCredentials) {
			if ([] !== $errors || null !== $url->getUsername() || null !== $url->getPassword()) {
				return null;
			}
			$rawUri = Uri::parse($trimmed);
			if (null !== $rawUri && null !== $rawUri->getRawUserInfo()) {
				return null;
			}
		} else {
			$hasInvalidCreds = false;
			foreach ($errors as $error) {
				if (UrlValidationErrorType::InvalidCredentials !== $error->type) {
					return null;
				}
				$hasInvalidCreds = true;
			}
			// Reject empty-userinfo authorities such as "https://@host/".
			if ($hasInvalidCreds && null === $url->getUsername() && null === $url->getPassword()) {
				return null;
			}
			$rawUri = Uri::parse($trimmed);
			if (null !== $rawUri && '' === $rawUri->getRawUserInfo()) {
				return null;
			}
		}

		$asciiHost = $url->getAsciiHost();
		if (null === $asciiHost || '' === $asciiHost) {
			return null;
		}

		$uri = Uri::parse($url->toAsciiString());
		if (
			null === $uri ||
			null === $uri->getScheme() ||
			strtolower($uri->getScheme()) !== $url->getScheme() ||
			null === $uri->getHost() ||
			'' === $uri->getHost()
		) {
			return null;
		}

		if (!$allowQuery && (null !== $uri->getRawQuery() || null !== $url->getQuery())) {
			return null;
		}
		if (!$allowFragment && (null !== $uri->getRawFragment() || null !== $url->getFragment())) {
			return null;
		}

		return $url;
	}

	/**
	 * Validates a root-relative internal path (starts with `/`, never `//`, `/\`,
	 * backslashes, spaces, or control characters). Does NOT trim input.
	 */
	#[\NoDiscard]
	public static function isSafeInternalPath(
		string $rawPath,
		bool $allowQuery = true,
		bool $allowFragment = true,
		int $maxLength = 2048,
	): bool {
		if (
			'' === $rawPath ||
			strlen($rawPath) > $maxLength ||
			!str_starts_with($rawPath, '/') ||
			str_starts_with($rawPath, '//') ||
			1 === preg_match('/[\x00-\x20\x7F\\\\]/', $rawPath)
		) {
			return false;
		}

		$errors = [];
		$resolved = Url::parse($rawPath, new Url(self::RELATIVE_BASE_URL), $errors);
		if (null === $resolved || [] !== $errors || self::RELATIVE_BASE_HOST !== $resolved->getAsciiHost()) {
			return false;
		}

		$uri = Uri::parse($resolved->toAsciiString());
		if (null === $uri || self::RELATIVE_BASE_HOST !== $uri->getHost()) {
			return false;
		}

		if (!$allowQuery && null !== $resolved->getQuery()) {
			return false;
		}
		if (!$allowFragment && null !== $resolved->getFragment()) {
			return false;
		}

		return true;
	}

	/**
	 * Sanitizes a web/link/redirect URL, returning the trimmed safe string or null.
	 *
	 * @param list<string> $allowedSchemes
	 */
	#[\NoDiscard]
	public static function sanitizeWebUrl(
		string $rawUrl,
		array $allowedSchemes = ['http', 'https'],
		bool $allowRootRelative = true,
		bool $allowFragmentOnly = false,
		bool $allowRelativePath = false,
		bool $allowCredentials = false,
		int $maxLength = 2048,
	): ?string {
		if (1 === preg_match('/[\x00-\x1F\x7F]/', $rawUrl)) {
			return null;
		}

		$trimmed = trim($rawUrl, ' ');
		if ('' === $trimmed || strlen($trimmed) > $maxLength || str_contains($trimmed, '\\')) {
			return null;
		}

		if (str_starts_with($trimmed, '/')) {
			return $allowRootRelative && self::isSafeInternalPath($trimmed, maxLength: $maxLength) ? $trimmed : null;
		}

		if (str_starts_with($trimmed, '#')) {
			if (!$allowFragmentOnly || str_contains($trimmed, ' ')) {
				return null;
			}
			$errors = [];
			$resolved = Url::parse($trimmed, new Url(self::RELATIVE_BASE_URL), $errors);

			return null !== $resolved && [] === $errors && self::RELATIVE_BASE_HOST === $resolved->getAsciiHost() ? $trimmed : null;
		}

		$normalizedSchemes = array_map('strtolower', $allowedSchemes);
		if (str_starts_with(strtolower($trimmed), 'mailto:')) {
			if (!in_array('mailto', $normalizedSchemes, true)) {
				return null;
			}
			$errors = [];
			$parsed = Url::parse($trimmed, null, $errors);
			if (null === $parsed || [] !== $errors || 'mailto' !== $parsed->getScheme() || '' === trim($parsed->getPath())) {
				return null;
			}

			return $trimmed;
		}

		$authoritySchemes = array_values(array_filter(
			$normalizedSchemes,
			static fn (string $s): bool => 'mailto' !== $s,
		));

		if ([] !== $authoritySchemes && null !== self::parseAbsoluteAuthorityUrl(
			$trimmed,
			allowedSchemes: $authoritySchemes,
			allowCredentials: $allowCredentials,
			maxLength: $maxLength,
		)) {
			return $trimmed;
		}

		if ($allowRelativePath) {
			if (str_contains($trimmed, ' ')) {
				return null;
			}
			// Reject any schemed input (including same-scheme "https:evil.com" or "javascript:alert(1)").
			$colonPos = strpos($trimmed, ':');
			$slashPos = strpos($trimmed, '/');
			$queryPos = strpos($trimmed, '?');
			$hashPos = strpos($trimmed, '#');
			if (
				false !== $colonPos &&
				(false === $slashPos || $colonPos < $slashPos) &&
				(false === $queryPos || $colonPos < $queryPos) &&
				(false === $hashPos || $colonPos < $hashPos)
			) {
				return null;
			}
			$rawUri = Uri::parse($trimmed);
			if (null !== $rawUri && (null !== $rawUri->getScheme() || null !== $rawUri->getHost())) {
				return null;
			}
			$errors = [];
			$resolved = Url::parse($trimmed, new Url(self::RELATIVE_BASE_URL), $errors);
			if (null !== $resolved && [] === $errors && self::RELATIVE_BASE_HOST === $resolved->getAsciiHost()) {
				return $trimmed;
			}
		}

		return null;
	}

	/**
	 * Extracts canonical `scheme://asciiHost[:nonDefaultPort]` origin.
	 *
	 * @param list<string> $allowedSchemes
	 */
	#[\NoDiscard]
	public static function extractOrigin(
		string $rawUrl,
		array $allowedSchemes = ['http', 'https'],
		bool $allowProtocolRelative = false,
		string $defaultScheme = 'https',
	): ?string {
		if (1 === preg_match('/[\x00-\x1F\x7F\\\\]/', $rawUrl)) {
			return null;
		}

		$trimmed = trim($rawUrl, ' ');
		if ('' === $trimmed) {
			return null;
		}

		$normalizedSchemes = array_map('strtolower', $allowedSchemes);
		if ($allowProtocolRelative && str_starts_with($trimmed, '//')) {
			$default = strtolower($defaultScheme);
			if (str_starts_with($trimmed, '///') || !in_array($default, $normalizedSchemes, true)) {
				return null;
			}
			$trimmed = $default.':'.$trimmed;
		}

		$url = self::parseAbsoluteAuthorityUrl($trimmed, allowedSchemes: $normalizedSchemes, allowCredentials: false);
		if (null === $url) {
			return null;
		}

		$host = $url->getAsciiHost();
		if (null === $host || '' === $host) {
			return null;
		}

		$port = $url->getPort();

		return $url->getScheme().'://'.$host.(null !== $port ? ':'.$port : '');
	}

	/**
	 * Extracts the lowercased ASCII/Punycode host from a URL, optionally stripping
	 * IPv6 brackets (`[::1]` -> `::1`) and trailing FQDN dot (`localhost.` -> `localhost`).
	 */
	#[\NoDiscard]
	public static function extractNormalizedHost(
		string $rawUrl,
		bool $stripIpv6Brackets = true,
		bool $stripTrailingDot = false,
		bool $allowProtocolRelative = false,
	): ?string {
		if (1 === preg_match('/[\x00-\x1F\x7F\\\\]/', $rawUrl)) {
			return null;
		}

		$trimmed = trim($rawUrl, ' ');
		if ('' === $trimmed) {
			return null;
		}

		if ($allowProtocolRelative && str_starts_with($trimmed, '//')) {
			if (str_starts_with($trimmed, '///')) {
				return null;
			}
			$trimmed = 'https:'.$trimmed;
		}

		$errors = [];
		$url = Url::parse($trimmed, null, $errors);
		if (null === $url || [] !== $errors) {
			return null;
		}

		$host = $url->getAsciiHost();
		if (null === $host || '' === $host) {
			return null;
		}

		if ($stripIpv6Brackets && str_starts_with($host, '[') && str_ends_with($host, ']')) {
			$host = substr($host, 1, -1);
		}
		if ($stripTrailingDot) {
			$host = rtrim($host, '.');
		}

		return '' !== $host ? strtolower($host) : null;
	}

	/**
	 * Validates a bare host/domain (and optional port). Does NOT trim input.
	 */
	#[\NoDiscard]
	public static function isValidHost(string $host, bool $allowPort = false): bool
	{
		if (
			'' === $host ||
			str_ends_with($host, ':') ||
			1 === preg_match('/[\x00-\x20\x7F\\\\\/?#@]/', $host)
		) {
			return false;
		}

		if (!$allowPort) {
			if (str_starts_with($host, '[')) {
				$closePos = strpos($host, ']');
				if (false === $closePos || str_contains(substr($host, $closePos + 1), ':')) {
					return false;
				}
			} elseif (str_contains($host, ':')) {
				return false;
			}
		}

		$errors = [];
		$url = Url::parse('https://'.$host, null, $errors);
		if (null === $url || [] !== $errors) {
			return false;
		}

		$asciiHost = $url->getAsciiHost();
		if (null === $asciiHost || '' === $asciiHost) {
			return false;
		}

		$uri = Uri::parse($url->toAsciiString());

		return null !== $uri &&
			null === $uri->getRawUserInfo() &&
			null === $uri->getRawQuery() &&
			null === $uri->getRawFragment();
	}

	/**
	 * Resolves a relative or absolute URL against an absolute base URL.
	 *
	 * @param list<string> $allowedSchemes
	 */
	#[\NoDiscard]
	public static function resolveRelativeUrl(
		string $url,
		string $baseUrl,
		array $allowedSchemes = ['http', 'https'],
	): ?string {
		if (1 === preg_match('/[\x00-\x1F\x7F\\\\]/', $url)) {
			return null;
		}

		$base = self::parseAbsoluteAuthorityUrl($baseUrl, allowedSchemes: $allowedSchemes);
		if (null === $base) {
			return null;
		}

		$trimmed = trim($url, ' ');
		if ('' === $trimmed) {
			return null;
		}

		$errors = [];
		$resolved = Url::parse($trimmed, $base, $errors);
		$normalizedSchemes = array_map('strtolower', $allowedSchemes);
		if (null === $resolved || [] !== $errors || !in_array($resolved->getScheme(), $normalizedSchemes, true)) {
			return null;
		}

		return $resolved->toAsciiString();
	}

	#[\NoDiscard]
	public static function extractPath(string $urlOrPath): ?string
	{
		return Uri::parse($urlOrPath)?->getPath();
	}

	/**
	 * Returns the raw (percent-encoded) query string so `%26` is not decoded before `parse_str()`.
	 */
	#[\NoDiscard]
	public static function extractRawQuery(string $urlOrPath): ?string
	{
		return Uri::parse($urlOrPath)?->getRawQuery();
	}
}
