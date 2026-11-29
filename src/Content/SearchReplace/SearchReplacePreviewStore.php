<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\SearchReplace;

use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/** Stores short-lived dry-run preview sessions (bound to user + site) and run summaries. */
final readonly class SearchReplacePreviewStore
{
	private const PREVIEW_TTL = 1800;
	private const RUN_TTL = 86400;

	public function __construct(
		#[Autowire(service: 'cache.database')]
		private CacheItemPoolInterface $cache,
	) {
	}

	/** @param array<string,mixed> $session */
	public function savePreview(array $session): string
	{
		$previewId = bin2hex(random_bytes(16));
		$item = $this->cache->getItem($this->previewKey($previewId));
		$item->set($session);
		$item->expiresAfter(self::PREVIEW_TTL);
		$this->cache->save($item);

		return $previewId;
	}

	/** @return array<string,mixed>|null */
	public function getPreview(string $previewId, int|string $userId, int|string $siteId): ?array
	{
		if (1 !== preg_match('/^[a-f0-9]{32}$/', $previewId)) {
			return null;
		}
		$item = $this->cache->getItem($this->previewKey($previewId));
		if (!$item->isHit()) {
			return null;
		}
		$data = $item->get();
		if (!is_array($data)) {
			return null;
		}
		if ((string) ($data['userId'] ?? '') !== (string) $userId || (string) ($data['siteId'] ?? '') !== (string) $siteId) {
			return null;
		}

		return $data;
	}

	/** @param array<string,mixed> $summary */
	public function saveRun(string $runId, array $summary): void
	{
		$item = $this->cache->getItem($this->runKey($runId));
		$item->set($summary);
		$item->expiresAfter(self::RUN_TTL);
		$this->cache->save($item);
	}

	/** @return array<string,mixed>|null */
	public function getRun(string $runId): ?array
	{
		if (1 !== preg_match('/^[a-f0-9]{32}$/', $runId)) {
			return null;
		}
		$item = $this->cache->getItem($this->runKey($runId));
		if (!$item->isHit()) {
			return null;
		}
		$data = $item->get();

		return is_array($data) ? $data : null;
	}

	private function previewKey(string $id): string
	{
		return 'iikiti_sr_preview_'.$id;
	}

	private function runKey(string $id): string
	{
		return 'iikiti_sr_run_'.$id;
	}
}
