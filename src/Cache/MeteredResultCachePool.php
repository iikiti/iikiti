<?php

declare(strict_types=1);

namespace iikiti\CMS\Cache;

use iikiti\CMS\Telemetry\RuntimeMetrics;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;

/**
 * PSR-6 wrapper scoped to Doctrine ORM result-cache queries so hit/miss telemetry
 * excludes unrelated shared-pool traffic (generation keys, presence, audit, embeds).
 */
final readonly class MeteredResultCachePool implements CacheItemPoolInterface
{
	public function __construct(
		private CacheItemPoolInterface $inner,
		private RuntimeMetrics $metrics,
	) {
	}

	public function getItem(string $key): CacheItemInterface
	{
		$item = $this->inner->getItem($key);
		$this->metrics->recordCacheLookup('database_query', $item->isHit());

		return $item;
	}

	/**
	 * @param string[] $keys
	 *
	 * @return iterable<string,CacheItemInterface>
	 */
	public function getItems(array $keys = []): iterable
	{
		$items = $this->inner->getItems($keys);
		foreach ($items as $key => $item) {
			$this->metrics->recordCacheLookup('database_query', $item->isHit());
			yield $key => $item;
		}
	}

	public function hasItem(string $key): bool
	{
		return $this->inner->hasItem($key);
	}

	public function clear(): bool
	{
		return $this->inner->clear();
	}

	public function deleteItem(string $key): bool
	{
		return $this->inner->deleteItem($key);
	}

	/** @param string[] $keys */
	public function deleteItems(array $keys): bool
	{
		return $this->inner->deleteItems($keys);
	}

	public function save(CacheItemInterface $item): bool
	{
		return $this->inner->save($item);
	}

	public function saveDeferred(CacheItemInterface $item): bool
	{
		return $this->inner->saveDeferred($item);
	}

	public function commit(): bool
	{
		return $this->inner->commit();
	}
}
