<?php

declare(strict_types=1);

namespace iikiti\CMS\Cache\Edge;

use iikiti\CMS\Cache\Tag\CacheTag;
use iikiti\CMS\Message\PurgeCacheTagsMessage;
use iikiti\CMS\Web\BlockEditor\Render\RenderedFragmentCache;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Single public entry point for invalidating server-side rendered fragments
 * and queueing post-commit edge/CDN cache purges.
 */
final readonly class CacheTagInvalidator
{
	public function __construct(
		private ?RenderedFragmentCache $renderedFragmentCache = null,
		private ?MessageBusInterface $messageBus = null,
		#[Autowire('%iikiti_cache.targeted_invalidation%')]
		private bool $targetedInvalidation = true,
	) {
	}

	/**
	 * @param list<string> $tags
	 */
	public function invalidate(int $siteId, array $tags, bool $highPriority = false, bool $fallbackGlobal = false): void
	{
		$validTags = array_values(array_unique(array_filter($tags, static fn (string $t): bool => CacheTag::isValid($t))));
		if (!$this->targetedInvalidation || $fallbackGlobal || [] === $validTags) {
			$this->renderedFragmentCache?->invalidateCmsDependencies();
		} else {
			$this->renderedFragmentCache?->invalidateTags($validTags);
		}

		if (null === $this->messageBus) {
			return;
		}
		if ([] === $validTags && !$fallbackGlobal) {
			return;
		}

		$this->messageBus->dispatch(new PurgeCacheTagsMessage(
			siteId: max(0, $siteId),
			tags: $validTags,
			highPriority: $highPriority,
			fanOutAllSites: 0 === $siteId || $fallbackGlobal,
		));
	}

	/**
	 * @param list<string> $urls
	 */
	public function purgeUrls(int $siteId, array $urls): void
	{
		$cleanUrls = array_values(array_unique(array_filter($urls, static fn (string $u): bool => '' !== trim($u))));
		if ([] === $cleanUrls || null === $this->messageBus) {
			return;
		}

		$this->messageBus->dispatch(new PurgeCacheTagsMessage(
			siteId: max(0, $siteId),
			urls: $cleanUrls,
		));
	}

	public function purgeAll(int $siteId, bool $highPriority = false): void
	{
		$this->renderedFragmentCache?->invalidateCmsDependencies();
		if (null === $this->messageBus) {
			return;
		}

		$this->messageBus->dispatch(new PurgeCacheTagsMessage(
			siteId: max(0, $siteId),
			purgeAll: true,
			highPriority: $highPriority,
			fanOutAllSites: 0 === $siteId,
		));
	}
}
