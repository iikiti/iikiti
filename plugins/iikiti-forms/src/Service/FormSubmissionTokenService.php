<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Service;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Secrets\SecretsApi;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Issues and verifies stateless HMAC-SHA256 submission tokens and partial tokens
 * keyed per-site via SecretsApi (`forms.token_hmac_key`), preserving edge caching.
 */
final readonly class FormSubmissionTokenService
{
	private const SECRET_KEY_NAME = 'forms.token_hmac_key';
	private const REPLAY_CACHE_PREFIX = 'forms_jti_used_';
	private const DEFAULT_TTL_SECONDS = 3600;

	public function __construct(
		private SecretsApi $secretsApi,
		private EntityManagerInterface $entityManager,
		#[Autowire(service: 'cache.app')]
		private CacheItemPoolInterface $cache,
	) {
	}

	/**
	 * @param array<string,mixed> $extraClaims
	 */
	public function issueToken(int $siteId, string $formSlug, string $purpose = 'submit', int $ttlSeconds = self::DEFAULT_TTL_SECONDS, array $extraClaims = []): string
	{
		$now = time();
		$claims = array_merge($extraClaims, [
			'sid' => $siteId,
			'slug' => $formSlug,
			'pur' => $purpose,
			'iat' => $now,
			'exp' => $now + max(60, $ttlSeconds),
			'jti' => bin2hex(random_bytes(12)),
		]);
		$encoded = $this->base64UrlEncode(json_encode($claims, JSON_THROW_ON_ERROR));
		$sig = $this->sign($siteId, $encoded);

		return $encoded.'.'.$sig;
	}

	/**
	 * @return array<string,mixed>|null
	 */
	public function verifyToken(int $siteId, string $formSlug, string $token, string $purpose = 'submit', bool $consumeReplay = true): ?array
	{
		$parts = explode('.', trim($token), 2);
		if (2 !== count($parts)) {
			return null;
		}
		[$encoded, $sig] = $parts;
		$expected = $this->sign($siteId, $encoded);
		if (!hash_equals($expected, $sig)) {
			return null;
		}

		$raw = $this->base64UrlDecode($encoded);
		if (null === $raw) {
			return null;
		}
		try {
			$claims = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
		} catch (\JsonException) {
			return null;
		}
		if (!is_array($claims)) {
			return null;
		}
		if ((int) ($claims['sid'] ?? 0) !== $siteId || ($claims['slug'] ?? '') !== $formSlug || ($claims['pur'] ?? '') !== $purpose) {
			return null;
		}
		$now = time();
		$exp = (int) ($claims['exp'] ?? 0);
		if ($exp < $now) {
			return null;
		}

		if ($consumeReplay) {
			$jti = is_string($claims['jti'] ?? null) ? $claims['jti'] : '';
			if ('' === $jti) {
				return null;
			}
			$cacheKey = self::REPLAY_CACHE_PREFIX.$jti;
			$item = $this->cache->getItem($cacheKey);
			if ($item->isHit()) {
				return null;
			}
			$item->set(true);
			$item->expiresAfter(max(60, $exp - $now));
			$this->cache->save($item);
		}

		return $claims;
	}

	public function hashIp(int $siteId, string $clientIp): string
	{
		$key = $this->getOrCreateHmacKey($siteId);
		try {
			return hash_hmac('sha256', 'forms:ip:v1:'.$clientIp, $key);
		} finally {
			sodium_memzero($key);
		}
	}

	public function hashIdentifier(int $siteId, string $kind, string $normalizedValue): string
	{
		$key = $this->getOrCreateHmacKey($siteId);
		try {
			return hash_hmac('sha256', 'forms:spam-id:v1:'.$kind.':'.$normalizedValue, $key);
		} finally {
			sodium_memzero($key);
		}
	}

	public function hashDraftToken(int $siteId, string $rawToken): string
	{
		$key = $this->getOrCreateHmacKey($siteId);
		try {
			return hash_hmac('sha256', 'forms:draft-token:v1:'.$rawToken, $key);
		} finally {
			sodium_memzero($key);
		}
	}

	public function hashDocumentToken(int $siteId, string $rawToken): string
	{
		$key = $this->getOrCreateHmacKey($siteId);
		try {
			return hash_hmac('sha256', 'forms:doc-token:v1:'.$rawToken, $key);
		} finally {
			sodium_memzero($key);
		}
	}

	/**
	 * Issues a cryptographic ownership proof binding a direct payment transaction
	 * to the caller's site, form slug, and bootstrap token jti so sequential IDs
	 * cannot be front-run or hijacked.
	 */
	public function issuePaymentOwnershipToken(
		int $siteId,
		string $formSlug,
		int $transactionId,
		string $bootstrapJti,
		int $ttlSeconds = self::DEFAULT_TTL_SECONDS,
	): string {
		return $this->issueToken($siteId, $formSlug, 'payment_owner', $ttlSeconds, [
			'tid' => $transactionId,
			'bjti' => $bootstrapJti,
		]);
	}

	public function verifyPaymentOwnershipToken(
		int $siteId,
		string $formSlug,
		int $transactionId,
		string $token,
		?string $expectedBootstrapJti = null,
	): bool {
		if ('' === trim($token) || $transactionId <= 0) {
			return false;
		}
		$claims = $this->verifyToken($siteId, $formSlug, $token, 'payment_owner', consumeReplay: false);
		if (null === $claims) {
			return false;
		}
		if ((int) ($claims['tid'] ?? 0) !== $transactionId) {
			return false;
		}
		if (null !== $expectedBootstrapJti && '' !== $expectedBootstrapJti) {
			$boundJti = is_string($claims['bjti'] ?? null) ? $claims['bjti'] : '';
			if ('' === $boundJti || !hash_equals($expectedBootstrapJti, $boundJti)) {
				return false;
			}
		}

		return true;
	}

	private function sign(int $siteId, string $payload): string
	{
		$key = $this->getOrCreateHmacKey($siteId);
		try {
			return $this->base64UrlEncode(hash_hmac('sha256', 'forms:token:v1:'.$payload, $key, true));
		} finally {
			sodium_memzero($key);
		}
	}

	private function getOrCreateHmacKey(int $siteId): string
	{
		$site = $this->entityManager->find(Site::class, $siteId);
		if (!$site instanceof Site) {
			throw new \RuntimeException(sprintf('Cannot derive form submission HMAC key: site #%d not found.', $siteId));
		}
		$existing = $this->secretsApi->get($site, self::SECRET_KEY_NAME);
		if (is_string($existing) && '' !== $existing) {
			return $existing;
		}
		$key = bin2hex(random_bytes(32));
		$this->secretsApi->set($site, self::SECRET_KEY_NAME, $key);
		$this->entityManager->flush();

		return $key;
	}

	private function base64UrlEncode(string $data): string
	{
		return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
	}

	private function base64UrlDecode(string $data): ?string
	{
		$padded = str_pad(strtr($data, '-_', '+/'), (int) (ceil(strlen($data) / 4) * 4), '=');
		$decoded = base64_decode($padded, true);

		return false === $decoded ? null : $decoded;
	}
}
