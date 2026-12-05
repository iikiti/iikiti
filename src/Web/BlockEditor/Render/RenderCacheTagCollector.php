<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\BlockEditor\Render;

use iikiti\CMS\Cache\Tag\CacheTag;
use iikiti\CMS\Cache\Tag\EdgeCacheMetadata;

/**
 * Collects cache-tag dependencies, uncacheable markers, and max-age caps
 * declared during widget, block, template, or plugin rendering.
 */
final class RenderCacheTagCollector
{
	/** @var array<string,true> */
	private array $tags = [];
	private bool $cacheable = true;
	private ?int $maxAge = null;
	/** @var array<string,true> */
	private array $uncacheableReasons = [];

	public function add(string $tag): void
	{
		$tag = trim($tag);
		if (!CacheTag::isValid($tag)) {
			return;
		}

		$this->tags[$tag] = true;
	}

	public function markUncacheable(string $reason): void
	{
		$this->cacheable = false;
		$reason = trim($reason);
		if ('' !== $reason) {
			$this->uncacheableReasons[$reason] = true;
		}
	}

	public function capMaxAge(int $seconds): void
	{
		if ($seconds <= 0) {
			return;
		}

		$this->maxAge = null === $this->maxAge ? $seconds : min($this->maxAge, $seconds);
	}

	public function isCacheable(): bool
	{
		return $this->cacheable;
	}

	public function maxAge(): ?int
	{
		return $this->maxAge;
	}

	/** @return list<string> */
	public function uncacheableReasons(): array
	{
		return array_keys($this->uncacheableReasons);
	}

	/** @return list<string> */
	public function all(): array
	{
		return array_keys($this->tags);
	}

	public function toEdgeMetadata(): EdgeCacheMetadata
	{
		return new EdgeCacheMetadata(
			$this->all(),
			$this->cacheable,
			$this->maxAge,
			$this->uncacheableReasons(),
		);
	}

	public function mergeFrom(self|EdgeCacheMetadata $other): void
	{
		$metadata = $other instanceof self ? $other->toEdgeMetadata() : $other;
		foreach ($metadata->tags as $tag) {
			$this->add($tag);
		}
		if (!$metadata->cacheable) {
			$this->cacheable = false;
			foreach ($metadata->uncacheableReasons as $reason) {
				$this->uncacheableReasons[$reason] = true;
			}
		}
		if (null !== $metadata->maxAge) {
			$this->capMaxAge($metadata->maxAge);
		}
	}
}
