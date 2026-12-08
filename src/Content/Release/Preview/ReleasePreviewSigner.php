<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Release\Preview;

use iikiti\CMS\Entity\Content\ContentReleasePreviewLink;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Signs and verifies site-wide release preview URLs, cookies, and exit tokens
 * using HMAC-SHA256 bound to `PREVIEW_SIGNING_SECRET` (with `APP_SECRET` fallback)
 * and the per-link `state_salt` + `site_id`.
 */
final readonly class ReleasePreviewSigner
{
	public const COOKIE_NAME = '__iikiti_rel_preview';
	public const SPLIT_HEADER_NAME = 'X-IIKITI-RELEASE-PREVIEW-TOKEN';

	private string $secret;

	public function __construct(
		#[Autowire('%env(default::PREVIEW_SIGNING_SECRET)%')]
		?string $previewSigningSecret = null,
		#[Autowire('%kernel.secret%')]
		string $kernelSecret = '',
	) {
		$candidate = is_string($previewSigningSecret) && '' !== trim($previewSigningSecret) ? trim($previewSigningSecret) : trim($kernelSecret);
		if ('' === $candidate) {
			throw new \LogicException('Release preview signing requires PREVIEW_SIGNING_SECRET or APP_SECRET.');
		}
		$this->secret = $candidate;
	}

	/** @return array{_expiration: int, _hash: string} */
	public function signUrlParams(ContentReleasePreviewLink $link): array
	{
		$exp = $link->getExpiresAt()->getTimestamp();
		$hash = $this->computeHash($link->getTokenId(), $exp, $link->getStateSalt(), $link->getSiteId(), 'url');

		return [
			'_expiration' => $exp,
			'_hash' => $hash,
		];
	}

	public function verifyUrlParams(ContentReleasePreviewLink $link, int $expiration, string $hash, int $nowTs): bool
	{
		if ($expiration <= $nowTs || $expiration > $link->getExpiresAt()->getTimestamp()) {
			return false;
		}
		$expected = $this->computeHash($link->getTokenId(), $expiration, $link->getStateSalt(), $link->getSiteId(), 'url');

		return hash_equals($expected, $hash);
	}

	public function buildCookieValue(ContentReleasePreviewLink $link, int $cookieExpirationTs): string
	{
		$sig = $this->computeHash($link->getTokenId(), $cookieExpirationTs, $link->getStateSalt(), $link->getSiteId(), 'cookie');

		return sprintf('%s.%d.%s', $link->getTokenId(), $cookieExpirationTs, $sig);
	}

	/**
	 * @return array{tokenId: string, exp: int, sig: string}|null
	 */
	public function parseCookieValue(string $raw): ?array
	{
		$parts = explode('.', trim($raw), 3);
		if (3 !== count($parts)) {
			return null;
		}
		[$tokenId, $expRaw, $sig] = $parts;
		if (1 !== preg_match('/^[a-f0-9]{32}$/', $tokenId) || !ctype_digit($expRaw) || 1 !== preg_match('/^[a-f0-9]{64}$/', $sig)) {
			return null;
		}

		return [
			'tokenId' => $tokenId,
			'exp' => (int) $expRaw,
			'sig' => $sig,
		];
	}

	public function verifyCookieSignature(ContentReleasePreviewLink $link, int $exp, string $sig, int $nowTs): bool
	{
		if ($exp <= $nowTs || $exp > $link->getExpiresAt()->getTimestamp()) {
			return false;
		}
		$expected = $this->computeHash($link->getTokenId(), $exp, $link->getStateSalt(), $link->getSiteId(), 'cookie');

		return hash_equals($expected, $sig);
	}

	public function buildExitToken(string $cookieValue): string
	{
		return hash_hmac('sha256', 'release_preview_exit|'.$cookieValue, $this->secret);
	}

	public function verifyExitToken(string $cookieValue, string $token): bool
	{
		if ('' === $cookieValue || '' === $token) {
			return false;
		}

		return hash_equals($this->buildExitToken($cookieValue), $token);
	}

	/**
	 * Strictly validates a relative path for preview redirects (prevents open redirects).
	 */
	public function sanitizeRelativePath(?string $path, string $fallback = '/'): string
	{
		if (null === $path) {
			return $fallback;
		}
		$trimmed = trim($path);
		if ('' === $trimmed || !str_starts_with($trimmed, '/') || str_starts_with($trimmed, '//')) {
			return $fallback;
		}
		if (1 === preg_match('/[\x00-\x1F\x7F\\\\]/', $trimmed)) {
			return $fallback;
		}

		return $trimmed;
	}

	private function computeHash(string $tokenId, int $exp, string $stateSalt, int $siteId, string $purpose): string
	{
		return hash_hmac('sha256', sprintf('%s|%s|%d|%s|%d', $purpose, $tokenId, $exp, $stateSalt, $siteId), $this->secret);
	}
}
