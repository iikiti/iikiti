<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\Navigation;

use Uri\Rfc3986\Uri;
use Uri\WhatWg\Url;

/**
 * Strict URL and taxonomy URL-pattern validator for navigation menu items,
 * backed by PHP 8.5's RFC 3986 ({@see Uri}) and WHATWG ({@see Url}) parsers.
 *
 * Rejects dangerous schemes (`javascript:`, `data:`, `vbscript:`), protocol-
 * relative URLs (`//...`, `/\...`), and ASCII control characters without
 * fragile regular expressions.
 */
final readonly class NavigationUrlValidator
{
	public const string DEFAULT_TAXONOMY_URL_PATTERN = '/{taxonomy_slug}/{term_path}';

	private const string RELATIVE_BASE_HOST = 'example.invalid';
	private const string RELATIVE_BASE_URL = 'https://example.invalid';

	public function validateUrl(string $rawUrl): string
	{
		$url = trim($rawUrl);
		if ('' === $url || strlen($url) > 2048) {
			throw new \InvalidArgumentException('URL must be between 1 and 2048 characters.');
		}

		$uri = Uri::parse($url);
		if (null === $uri) {
			throw new \InvalidArgumentException('URL is malformed or contains invalid characters.');
		}

		$scheme = $uri->getScheme();
		$host = $uri->getHost();

		if (null === $scheme) {
			if (null !== $host) {
				throw new \InvalidArgumentException('Protocol-relative URLs are not allowed.');
			}

			$path = $uri->getPath();
			$isRootRelative = str_starts_with($path, '/');
			$isFragmentOnly = '' === $path && null === $uri->getQuery() && null !== $uri->getFragment();
			if (!$isRootRelative && !$isFragmentOnly) {
				throw new \InvalidArgumentException('URL must start with "/", "#", "http://", or "https://".');
			}

			$resolved = Url::parse($url, new Url(self::RELATIVE_BASE_URL));
			if (null === $resolved || self::RELATIVE_BASE_HOST !== $resolved->getAsciiHost()) {
				throw new \InvalidArgumentException('Relative URL resolves outside the current origin.');
			}

			return $url;
		}

		if (!in_array(strtolower($scheme), ['http', 'https'], true)) {
			throw new \InvalidArgumentException('URL must start with "/", "#", "http://", or "https://".');
		}
		if (null === $host || '' === $host) {
			throw new \InvalidArgumentException('Absolute URL must include a valid host.');
		}

		$whatWg = Url::parse($url);
		if (
			null === $whatWg ||
			!in_array($whatWg->getScheme(), ['http', 'https'], true) ||
			null === $whatWg->getAsciiHost() ||
			'' === $whatWg->getAsciiHost()
		) {
			throw new \InvalidArgumentException('Absolute URL must include a valid host.');
		}

		return $url;
	}

	public function validateUrlPattern(?string $rawPattern): string
	{
		if (null === $rawPattern || '' === trim($rawPattern)) {
			return self::DEFAULT_TAXONOMY_URL_PATTERN;
		}

		$pattern = trim($rawPattern);
		if (strlen($pattern) > 256) {
			throw new \InvalidArgumentException('URL pattern must be at most 256 characters.');
		}

		$sample = strtr($pattern, [
			'{taxonomy_slug}' => 'tax',
			'{term_slug}' => 'term',
			'{term_path}' => 'a/b',
		]);

		if (str_contains($sample, '{') || str_contains($sample, '}')) {
			throw new \InvalidArgumentException('URL pattern contains an unsupported token.');
		}

		$uri = Uri::parse($sample);
		if (
			null === $uri ||
			null !== $uri->getScheme() ||
			null !== $uri->getHost() ||
			!str_starts_with($uri->getPath(), '/')
		) {
			throw new \InvalidArgumentException('URL pattern must be a valid root-relative path starting with a single "/".');
		}

		$resolved = Url::parse($sample, new Url(self::RELATIVE_BASE_URL));
		if (null === $resolved || self::RELATIVE_BASE_HOST !== $resolved->getAsciiHost()) {
			throw new \InvalidArgumentException('URL pattern resolves outside the current origin.');
		}

		return $pattern;
	}

	public function renderTaxonomyTermUrl(string $pattern, string $taxonomySlug, string $termSlug, string $termPath): string
	{
		$safePattern = $this->validateUrlPattern($pattern);
		$encodedTax = rawurlencode(trim($taxonomySlug, '/'));
		$encodedSlug = rawurlencode(trim($termSlug, '/'));
		$encodedPath = implode('/', array_map('rawurlencode', array_filter(
			explode('/', trim($termPath, '/')),
			static fn (string $seg): bool => '' !== $seg,
		)));

		$rendered = strtr($safePattern, [
			'{taxonomy_slug}' => $encodedTax,
			'{term_slug}' => $encodedSlug,
			'{term_path}' => '' !== $encodedPath ? $encodedPath : $encodedSlug,
		]);

		$uri = Uri::parse($rendered);
		if (null === $uri) {
			throw new \InvalidArgumentException('Rendered taxonomy term URL is invalid.');
		}

		// Collapse accidental duplicate slashes in the path component while preserving query/fragment.
		$segments = array_values(array_filter(
			explode('/', $uri->getPath()),
			static fn (string $seg): bool => '' !== $seg,
		));
		$normalizedPath = '/'.implode('/', $segments);
		$final = $normalizedPath;
		if (null !== $uri->getQuery()) {
			$final .= '?'.$uri->getQuery();
		}
		if (null !== $uri->getFragment()) {
			$final .= '#'.$uri->getFragment();
		}

		return $this->validateUrl($final);
	}
}
