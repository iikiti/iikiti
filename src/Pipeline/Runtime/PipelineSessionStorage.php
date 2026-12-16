<?php

declare(strict_types=1);

namespace iikiti\CMS\Pipeline\Runtime;

use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\HttpFoundation\Exception\SessionNotFoundException;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Ephemeral state storage for interactive pipelines (e.g. Login/MFA, Multi-Page Forms).
 * Uses the active PHP session on stateful routes, and falls back to a short-TTL
 * server-side cache pool (`cache.app`) on stateless `/api` routes so multi-request
 * GET -> POST flows persist reliably without writing secrets to the database.
 */
final class PipelineSessionStorage implements ResetInterface
{
	private const SESSION_PREFIX = '_iikiti_pipeline_state.';
	private const CACHE_TTL_SECONDS = 900;

	/** @var array<string, array<string, mixed>> Fallback in-memory store for unit tests without session/cache */
	private array $memoryFallback = [];

	public function __construct(
		private readonly ?RequestStack $requestStack = null,
		private readonly ?CacheItemPoolInterface $cachePool = null,
	) {
	}

	/** @return array<string, mixed>|null */
	public function get(string $flowKey): ?array
	{
		$session = $this->resolveSession();
		if (null !== $session) {
			$data = $session->get(self::SESSION_PREFIX . $flowKey);

			return is_array($data) ? $data : null;
		}

		if (null !== $this->cachePool) {
			$item = $this->cachePool->getItem($this->cacheKey($flowKey));
			if ($item->isHit() && is_array($item->get())) {
				return $item->get();
			}

			return null;
		}

		return $this->memoryFallback[$flowKey] ?? null;
	}

	/** @param array<string, mixed> $state */
	public function set(string $flowKey, array $state): void
	{
		$session = $this->resolveSession();
		if (null !== $session) {
			$session->set(self::SESSION_PREFIX . $flowKey, $state);

			return;
		}

		if (null !== $this->cachePool) {
			$item = $this->cachePool->getItem($this->cacheKey($flowKey));
			$item->set($state);
			$item->expiresAfter(self::CACHE_TTL_SECONDS);
			$this->cachePool->save($item);

			return;
		}

		$this->memoryFallback[$flowKey] = $state;
	}

	public function clear(string $flowKey): void
	{
		$session = $this->resolveSession();
		if (null !== $session) {
			$session->remove(self::SESSION_PREFIX . $flowKey);

			return;
		}

		if (null !== $this->cachePool) {
			$this->cachePool->deleteItem($this->cacheKey($flowKey));

			return;
		}

		unset($this->memoryFallback[$flowKey]);
	}

	public function reset(): void
	{
		$this->memoryFallback = [];
	}

	private function cacheKey(string $flowKey): string
	{
		return 'pipeline_state_' . hash('sha256', $flowKey);
	}

	private function resolveSession(): ?SessionInterface
	{
		$request = $this->requestStack?->getCurrentRequest();
		if (null === $request || !$request->hasSession()) {
			return null;
		}

		try {
			return $request->getSession();
		} catch (SessionNotFoundException) {
			return null;
		}
	}
}
