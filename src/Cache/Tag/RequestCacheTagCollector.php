<?php

declare(strict_types=1);

namespace iikiti\CMS\Cache\Tag;

use iikiti\CMS\Web\BlockEditor\Render\RenderCacheTagCollector;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Request-scoped collector of cache tags, uncacheable markers, and max-age caps.
 *
 * Automatically reset between requests via ResetInterface. Safe across cooperative
 * PHP Fibers within a single request because each mutation is an atomic array or
 * scalar write.
 */
final class RequestCacheTagCollector implements ResetInterface
{
	private RenderCacheTagCollector $collector;
	private readonly CacheTag $cacheTag;

	public function __construct(?CacheTag $cacheTag = null)
	{
		$this->cacheTag = $cacheTag ?? new CacheTag('');
		$this->collector = new RenderCacheTagCollector();
	}

	public function add(string $tag): void
	{
		$this->collector->add($tag);
	}

	public function addObject(int|string $id): void
	{
		try {
			$this->collector->add($this->cacheTag->object($id));
		} catch (\InvalidArgumentException) {
		}
	}

	public function addSite(int|string $siteId): void
	{
		try {
			$this->collector->add($this->cacheTag->site($siteId));
		} catch (\InvalidArgumentException) {
		}
	}

	public function addListing(int|string $siteId, string $contentType): void
	{
		try {
			$this->collector->add($this->cacheTag->listing($siteId, $contentType));
		} catch (\InvalidArgumentException) {
		}
	}

	public function markUncacheable(string $reason): void
	{
		$this->collector->markUncacheable($reason);
	}

	public function capMaxAge(int $seconds): void
	{
		$this->collector->capMaxAge($seconds);
	}

	public function merge(RenderCacheTagCollector|EdgeCacheMetadata $other): void
	{
		$this->collector->mergeFrom($other);
	}

	public function snapshot(): EdgeCacheMetadata
	{
		return $this->collector->toEdgeMetadata();
	}

	public function reset(): void
	{
		$this->collector = new RenderCacheTagCollector();
	}
}
