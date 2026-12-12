<?php

declare(strict_types=1);

namespace iikiti\Extension\SsoScim\Security;

use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Enforced rate limiter for SCIM endpoints:
 * - IP-keyed auth-failure limiter (protects DB & audit load)
 * - Per-client token bucket (default 1200 req/min, configurable via IIKITI_SCIM_RATE_LIMIT_PER_MIN)
 * - Sampled auth-failure audit gate (<= 1 audit per IP per minute)
 */
class ScimRateLimiter
{
	private const int DEFAULT_CLIENT_LIMIT_PER_MIN = 1200;
	private const int AUTH_FAILURE_LIMIT_PER_MIN = 30;
	private const int WINDOW_SECONDS = 60;

	public function __construct(
		#[Autowire(service: 'cache.app')]
		private readonly CacheItemPoolInterface $cache,
	) {
	}

	/**
	 * @return array{allowed: bool, retryAfter: int}
	 */
	public function consumeClientBudget(int $clientId, int $cost = 1): array
	{
		$limit = $this->resolveClientLimit();
		$bucket = (int) floor(time() / self::WINDOW_SECONDS);
		$key = sprintf('scim_rl_client_%d_%d', $clientId, $bucket);

		return $this->consumeWindow($key, $limit, max(1, $cost));
	}

	/**
	 * @return array{allowed: bool, retryAfter: int}
	 */
	public function checkAuthFailureLimit(string $ip): array
	{
		$bucket = (int) floor(time() / self::WINDOW_SECONDS);
		$key = sprintf('scim_rl_authfail_%s_%d', hash('sha256', $ip), $bucket);
		$item = $this->cache->getItem($key);
		$count = $item->isHit() && is_int($item->get()) ? $item->get() : 0;

		if ($count >= self::AUTH_FAILURE_LIMIT_PER_MIN) {
			$retryAfter = max(1, (($bucket + 1) * self::WINDOW_SECONDS) - time());

			return ['allowed' => false, 'retryAfter' => $retryAfter];
		}

		return ['allowed' => true, 'retryAfter' => 0];
	}

	public function recordAuthFailure(string $ip): void
	{
		$bucket = (int) floor(time() / self::WINDOW_SECONDS);
		$key = sprintf('scim_rl_authfail_%s_%d', hash('sha256', $ip), $bucket);
		$item = $this->cache->getItem($key);
		$count = $item->isHit() && is_int($item->get()) ? $item->get() : 0;
		$item->set($count + 1);
		$item->expiresAfter(self::WINDOW_SECONDS + 5);
		$this->cache->save($item);
	}

	public function shouldAuditAuthFailure(string $ip): bool
	{
		$bucket = (int) floor(time() / self::WINDOW_SECONDS);
		$key = sprintf('scim_audit_authfail_%s_%d', hash('sha256', $ip), $bucket);
		$item = $this->cache->getItem($key);
		if ($item->isHit()) {
			return false;
		}
		$item->set(true);
		$item->expiresAfter(self::WINDOW_SECONDS);
		$this->cache->save($item);

		return true;
	}

	/**
	 * @return array{allowed: bool, retryAfter: int}
	 */
	private function consumeWindow(string $key, int $limit, int $cost): array
	{
		$item = $this->cache->getItem($key);
		$used = $item->isHit() && is_int($item->get()) ? $item->get() : 0;
		$next = $used + $cost;

		if ($next > $limit) {
			$bucket = (int) floor(time() / self::WINDOW_SECONDS);
			$retryAfter = max(1, (($bucket + 1) * self::WINDOW_SECONDS) - time());

			return ['allowed' => false, 'retryAfter' => $retryAfter];
		}

		$item->set($next);
		$item->expiresAfter(self::WINDOW_SECONDS + 5);
		$this->cache->save($item);

		return ['allowed' => true, 'retryAfter' => 0];
	}

	private function resolveClientLimit(): int
	{
		$raw = $_ENV['IIKITI_SCIM_RATE_LIMIT_PER_MIN'] ?? $_SERVER['IIKITI_SCIM_RATE_LIMIT_PER_MIN'] ?? getenv('IIKITI_SCIM_RATE_LIMIT_PER_MIN');
		if (is_numeric($raw) && (int) $raw > 0) {
			return (int) $raw;
		}

		return self::DEFAULT_CLIENT_LIMIT_PER_MIN;
	}
}
