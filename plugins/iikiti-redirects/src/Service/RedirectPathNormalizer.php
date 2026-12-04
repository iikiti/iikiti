<?php

declare(strict_types=1);

namespace iikiti\Extension\Redirects\Service;

use iikiti\CMS\Web\Routing\ReservedRoutePrefixRegistry;

/**
 * Normalizes public URL paths and redirect source patterns and bridges the
 * leading-slash convention (`redirect_rules`) with core routing tables
 * (`page_route_paths`, `custom_content_route_paths`).
 */
final readonly class RedirectPathNormalizer
{
	public const MAX_PATH_LENGTH = 512;

	public function __construct(
		private ReservedRoutePrefixRegistry $reservedPrefixes,
	) {
	}

	/**
	 * Normalizes a request path for matching or 404 tracking.
	 * Returns null when the path is empty/root, contains control characters,
	 * exceeds max length, or hits a reserved system prefix.
	 */
	public function normalizeRequestPath(string $rawPath): ?string
	{
		$path = $this->cleanPath($rawPath);
		if (null === $path || '/' === $path) {
			return null;
		}
		if ($this->reservedPrefixes->isReserved($this->toRoutePath($path))) {
			return null;
		}

		return $path;
	}

	/**
	 * Normalizes an exact or prefix redirect source pattern.
	 *
	 * @throws \InvalidArgumentException
	 */
	public function normalizeSourcePattern(string $rawPath): string
	{
		$trimmed = trim($rawPath);
		if ('' === $trimmed) {
			throw new \InvalidArgumentException('Source pattern cannot be empty.');
		}
		if (str_contains($trimmed, '?') || str_contains($trimmed, '#')) {
			throw new \InvalidArgumentException('Source pattern must be a path without query string or fragment.');
		}
		$path = $this->cleanPath($trimmed);
		if (null === $path) {
			throw new \InvalidArgumentException('Source pattern contains invalid control characters or exceeds 512 characters.');
		}
		if ('/' === $path) {
			throw new \InvalidArgumentException('Root path "/" cannot be used as a redirect source.');
		}
		if ($this->reservedPrefixes->isReserved($this->toRoutePath($path))) {
			throw new \InvalidArgumentException(sprintf('Source pattern "%s" uses a reserved system prefix.', $path));
		}

		return $path;
	}

	public function toRoutePath(string $normalizedPath): string
	{
		return ltrim($normalizedPath, '/');
	}

	public function fromRoutePath(string $routePath): string
	{
		$trimmed = trim($routePath, " \t\n\r\0\x0B/");

		return '' === $trimmed ? '/' : '/'.strtolower($trimmed);
	}

	private function cleanPath(string $rawPath): ?string
	{
		if (1 === preg_match('/[\x00-\x1F\x7F\\\\]/', $rawPath)) {
			return null;
		}
		$collapsed = preg_replace('#/+#', '/', trim($rawPath)) ?? '';
		if ('' === $collapsed) {
			return null;
		}
		if (!str_starts_with($collapsed, '/')) {
			$collapsed = '/'.$collapsed;
		}
		$normalized = rtrim($collapsed, '/');
		if ('' === $normalized) {
			return '/';
		}
		$normalized = strtolower($normalized);
		if (strlen($normalized) > self::MAX_PATH_LENGTH) {
			return null;
		}

		return $normalized;
	}
}
