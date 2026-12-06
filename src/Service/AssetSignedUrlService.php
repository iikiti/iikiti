<?php

declare(strict_types=1);

namespace iikiti\CMS\Service;

use iikiti\CMS\Entity\AbstractDigitalAsset;
use iikiti\CMS\Entity\Object\ExternalDigitalAsset;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Url\UriHelper;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\UriSigner;

/**
 * Generates and verifies short-lived HMAC-SHA256 signed URLs for digital asset
 * delivery using Symfony's {@see UriSigner}.
 *
 * Supports comma-separated rotating secrets in `ASSET_SIGNING_SECRET` (first
 * signs, all verify), `_expiration` / `_hash` query parameters, and a hidden
 * state token bound to the asset's checksum and current version.
 */
final readonly class AssetSignedUrlService
{
	public const MIN_TTL_SECONDS = 1;
	public const MAX_TTL_SECONDS = 86400;
	public const DEFAULT_TTL_SECONDS = 900;

	/** @var list<string> */
	public const ALLOWED_DISPOSITIONS = ['inline', 'attachment'];

	private const TOKEN_PATTERN = '/^[a-f0-9]{64}$/';
	private const VARIANT_PATTERN = '/^[a-z][a-z0-9_-]{0,63}$/';

	public function __construct(
		#[Autowire('%asset_signing_secret%')]
		private string $signingSecret = '',
		#[Autowire('%kernel.secret%')]
		private string $applicationSecret = '',
		private ?ClockInterface $clock = null,
	) {
	}

	/**
	 * @return array{url: string, expiresAt: string, signature: string}
	 */
	public function generate(
		AbstractDigitalAsset $asset,
		Site $site,
		string $variant = 'original',
		int $ttlSeconds = self::DEFAULT_TTL_SECONDS,
		string $disposition = 'inline',
		?int $version = null,
		?int $now = null,
	): array {
		$publicToken = $asset->getPublicToken();
		if (1 !== preg_match(self::TOKEN_PATTERN, $publicToken)) {
			throw new \InvalidArgumentException('Asset public token is invalid.');
		}
		if (1 !== preg_match(self::VARIANT_PATTERN, $variant)) {
			throw new \InvalidArgumentException('Asset variant key is invalid.');
		}
		if ($ttlSeconds < self::MIN_TTL_SECONDS || $ttlSeconds > self::MAX_TTL_SECONDS) {
			throw new \InvalidArgumentException(sprintf('Signed URL TTL must be between %d and %d seconds.', self::MIN_TTL_SECONDS, self::MAX_TTL_SECONDS));
		}
		if (!in_array($disposition, self::ALLOWED_DISPOSITIONS, true)) {
			throw new \InvalidArgumentException('Signed URL disposition must be "inline" or "attachment".');
		}
		if (null !== $version && $version < 1) {
			throw new \InvalidArgumentException('Signed URL version must be a positive integer.');
		}

		$siteId = $site->getId();
		if (null === $siteId || 1 !== preg_match('/^\d+$/', (string) $siteId)) {
			throw new \InvalidArgumentException('Target site must have a persisted numeric ID.');
		}

		$baseNow = $now ?? $this->clock?->now()->getTimestamp() ?? time();
		$expiresTimestamp = $baseNow + $ttlSeconds;

		$query = [
			'site' => (string) $siteId,
			'd' => $disposition,
		];
		if (null !== $version) {
			$query['v'] = (string) $version;
		}

		$unsignedUri = '/assets/signed/'.$publicToken.'/'.$variant.'?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986);
		$signedUri = $this->createSigner($now)->sign($unsignedUri, $expiresTimestamp, self::stateToken($asset));

		$signedQuery = [];
		parse_str(UriHelper::extractRawQuery($signedUri) ?? '', $signedQuery);
		$signature = is_string($signedQuery['_hash'] ?? null) ? $signedQuery['_hash'] : '';

		return [
			'url' => $signedUri,
			'expiresAt' => \DateTimeImmutable::createFromTimestamp($expiresTimestamp)->format(\DateTimeInterface::ATOM),
			'signature' => $signature,
		];
	}

	#[\NoDiscard]
	public function verifyRequest(
		Request $request,
		AbstractDigitalAsset $asset,
		Site $site,
		string $variant,
		?int $now = null,
	): bool {
		$currentSiteId = $site->getId();
		$query = $request->query->all();
		$siteParam = $query['site'] ?? null;
		$expParam = $query['_expiration'] ?? null;
		$hashParam = $query['_hash'] ?? null;
		$disposition = $query['d'] ?? 'inline';
		$versionParam = $query['v'] ?? null;

		if (
			null === $currentSiteId ||
			!is_string($siteParam) ||
			$siteParam !== (string) $currentSiteId ||
			!is_string($expParam) ||
			!ctype_digit($expParam) ||
			!is_string($hashParam) ||
			'' === $hashParam ||
			!is_string($disposition)
		) {
			return false;
		}

		$version = null;
		if (null !== $versionParam && '' !== $versionParam) {
			if (!is_string($versionParam) || !ctype_digit($versionParam)) {
				return false;
			}
			$version = (int) $versionParam;
		}

		return $this->verify(
			$asset->getPublicToken(),
			$variant,
			$currentSiteId,
			(int) $expParam,
			$disposition,
			$hashParam,
			$version,
			$now,
			self::stateToken($asset),
		);
	}

	public function verify(
		string $publicToken,
		string $variant,
		int|string $siteId,
		int $expiresAt,
		string $disposition,
		string $signature,
		?int $version = null,
		?int $now = null,
		?string $state = null,
	): bool {
		if (1 !== preg_match(self::TOKEN_PATTERN, $publicToken)) {
			return false;
		}
		if (1 !== preg_match(self::VARIANT_PATTERN, $variant)) {
			return false;
		}
		$normalizedSiteId = (string) $siteId;
		if (1 !== preg_match('/^\d+$/', $normalizedSiteId)) {
			return false;
		}
		if (!in_array($disposition, self::ALLOWED_DISPOSITIONS, true)) {
			return false;
		}
		if (null !== $version && $version < 1) {
			return false;
		}
		if ('' === $signature || 1 !== preg_match('/^[A-Za-z0-9_-]{43}$/', $signature)) {
			return false;
		}

		$params = [
			'_expiration' => (string) $expiresAt,
			'_hash' => $signature,
			'site' => $normalizedSiteId,
			'd' => $disposition,
		];
		if (null !== $version) {
			$params['v'] = (string) $version;
		}

		$signedUri = '/assets/signed/'.$publicToken.'/'.$variant.'?'.http_build_query($params, '', '&', PHP_QUERY_RFC3986);

		return $this->createSigner($now)->check($signedUri, $state);
	}

	public static function stateToken(AbstractDigitalAsset $asset): string
	{
		if ($asset instanceof ExternalDigitalAsset) {
			return ($asset->getChecksum() ?? '').':'.$asset->getCurrentVersion().':'.hash('sha256', (string) $asset->getExternalUri());
		}

		return ($asset->getChecksum() ?? '').':'.$asset->getCurrentVersion();
	}

	private function createSigner(?int $now = null): UriSigner
	{
		$clock = null !== $now ? new class($now) implements ClockInterface {
			public function __construct(private readonly int $timestamp)
			{
			}

			public function now(): \DateTimeImmutable
			{
				return \DateTimeImmutable::createFromTimestamp($this->timestamp);
			}
		} : $this->clock;

		return new UriSigner($this->secrets(), '_hash', '_expiration', $clock);
	}

	/**
	 * @return non-empty-list<string>
	 */
	private function secrets(): array
	{
		if ('' !== trim($this->signingSecret)) {
			$parts = array_values(array_filter(
				array_map('trim', explode(',', $this->signingSecret)),
				static fn (string $secret): bool => '' !== $secret,
			));
			if ([] !== $parts) {
				return $parts;
			}
		}

		$fallback = trim($this->applicationSecret);
		if ('' === $fallback) {
			throw new \RuntimeException('An asset signing secret or APP_SECRET must be configured.');
		}

		return [$fallback];
	}
}
