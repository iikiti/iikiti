<?php

declare(strict_types=1);

namespace iikiti\CMS\Event\Subscriber;

use iikiti\CMS\Cache\Edge\CacheTagInvalidator;
use iikiti\CMS\Cache\Tag\CacheTag;
use iikiti\CMS\Content\Publishing\Event\ContentPublishingEvent;
use iikiti\CMS\Content\Publishing\Event\ContentPublishingEvents;
use iikiti\CMS\Event\DigitalAssetEvent;
use iikiti\CMS\Event\DigitalAssetEvents;
use iikiti\CMS\Event\PagePathsChangedEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Triggers targeted cache-tag invalidations for domain events that affect
 * public visibility, scheduled publishing/unpublishing, asset expiry/replacement,
 * and route path changes.
 */
final readonly class EdgeCacheDomainEventSubscriber implements EventSubscriberInterface
{
	public function __construct(
		private CacheTagInvalidator $invalidator,
		private CacheTag $cacheTag,
	) {
	}

	public static function getSubscribedEvents(): array
	{
		return [
			ContentPublishingEvents::PUBLISHED => 'onContentPublished',
			ContentPublishingEvents::UNPUBLISHED => 'onContentUnpublished',
			ContentPublishingEvents::ARCHIVED => 'onContentUnpublished',
			DigitalAssetEvents::UPDATED => 'onAssetChanged',
			DigitalAssetEvents::REPLACED => 'onAssetHighPriority',
			DigitalAssetEvents::DELETED => 'onAssetHighPriority',
			DigitalAssetEvents::EXPIRED => 'onAssetHighPriority',
			PagePathsChangedEvent::class => 'onPagePathsChanged',
		];
	}

	public function onContentPublished(ContentPublishingEvent $event): void
	{
		$this->invalidatePublishingEvent($event, highPriority: false);
	}

	public function onContentUnpublished(ContentPublishingEvent $event): void
	{
		$this->invalidatePublishingEvent($event, highPriority: true);
	}

	public function onAssetChanged(DigitalAssetEvent $event): void
	{
		$this->invalidateAssetEvent($event, highPriority: false);
	}

	public function onAssetHighPriority(DigitalAssetEvent $event): void
	{
		$this->invalidateAssetEvent($event, highPriority: true);
	}

	public function onPagePathsChanged(PagePathsChangedEvent $event): void
	{
		$siteId = $event->siteId;
		if ($siteId <= 0) {
			return;
		}
		$tags = [
			$this->cacheTag->listing($siteId, 'page'),
			$this->cacheTag->listing($siteId, 'objects'),
			$this->cacheTag->site($siteId),
		];
		$this->invalidator->invalidate($siteId, $tags);
	}

	private function invalidatePublishingEvent(ContentPublishingEvent $event, bool $highPriority): void
	{
		$siteId = max(0, $event->siteId);
		$tags = [];
		if ($event->objectId > 0) {
			$tags[] = $this->cacheTag->object($event->objectId);
		}
		if ($siteId > 0) {
			$tags[] = $this->cacheTag->listing($siteId, 'page');
			$tags[] = $this->cacheTag->listing($siteId, 'objects');
		}
		if ([] !== $tags) {
			$this->invalidator->invalidate($siteId, $tags, highPriority: $highPriority);
		}
	}

	private function invalidateAssetEvent(DigitalAssetEvent $event, bool $highPriority): void
	{
		$asset = $event->getAsset();
		$assetId = $asset->getId();
		if (null === $assetId) {
			return;
		}
		$siteId = max(0, (int) $asset->getSiteId());
		$this->invalidator->invalidate($siteId, [$this->cacheTag->object($assetId)], highPriority: $highPriority);
	}
}
