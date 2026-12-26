<?php

declare(strict_types=1);

namespace iikiti\Extension\CspReporting\Service;

use iikiti\CMS\Url\UriHelper;

/**
 * Normalizes raw CSP violation report URIs into canonical origin keys, paths,
 * and deduplication fingerprints while filtering non-actionable browser noise.
 */
final class CspOriginNormalizer
{
	/** @var list<string> */
	private const NOISE_SCHEMES = [
		'chrome-extension',
		'moz-extension',
		'safari-extension',
		'safari-web-extension',
		'ms-browser-extension',
		'about',
		'blob',
		'filesystem',
		'wasm-eval',
		'trusted-types-sink',
	];

	/** @var array<string, string> */
	private const SPECIAL_TOKENS = [
		'inline' => 'inline',
		'eval' => 'eval',
		'data' => 'data',
		'self' => 'self',
	];

	public static function isNoiseBlockedUri(?string $blockedUri): bool
	{
		if (null === $blockedUri) {
			return false;
		}

		$trimmed = strtolower(trim($blockedUri));
		if ('' === $trimmed) {
			return false;
		}

		foreach (self::NOISE_SCHEMES as $scheme) {
			if ($trimmed === $scheme || str_starts_with($trimmed, $scheme.':')) {
				return true;
			}
		}

		return false;
	}

	public static function normalizeBlockedOrigin(?string $blockedUri): ?string
	{
		if (null === $blockedUri) {
			return null;
		}

		$trimmed = trim($blockedUri);
		if ('' === $trimmed) {
			return null;
		}

		$lower = strtolower($trimmed);
		if (isset(self::SPECIAL_TOKENS[$lower])) {
			return self::SPECIAL_TOKENS[$lower];
		}

		if (str_starts_with($lower, 'data:')) {
			return 'data';
		}

		if (!str_contains($trimmed, '://')) {
			// Handle bare scheme tokens such as "https" or "http".
			if (1 === preg_match('/^[a-z][a-z0-9+.-]*$/i', $trimmed)) {
				return $lower;
			}

			return mb_substr($lower, 0, 255);
		}

		$origin = UriHelper::extractOrigin($trimmed);
		if (null === $origin) {
			return mb_substr($lower, 0, 255);
		}

		return mb_substr(strtolower($origin), 0, 255);
	}

	public static function extractDocumentPath(?string $documentUri): ?string
	{
		if (null === $documentUri) {
			return null;
		}

		$trimmed = trim($documentUri);
		if ('' === $trimmed) {
			return null;
		}

		$path = UriHelper::extractPath($trimmed);
		if (null === $path || '' === $path) {
			return '/';
		}

		return mb_substr($path, 0, 512);
	}

	public static function computeFingerprint(
		int|string $siteId,
		?string $effectiveDirective,
		?string $blockedOrigin,
		?string $documentPath,
	): string {
		$payload = implode('|', [
			(string) $siteId,
			strtolower(trim($effectiveDirective ?? '')),
			strtolower(trim($blockedOrigin ?? '')),
			trim($documentPath ?? ''),
		]);

		return hash('sha256', $payload);
	}
}
