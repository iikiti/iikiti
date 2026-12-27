<?php

declare(strict_types=1);

namespace iikiti\CMS\Pipeline\Core;

use iikiti\CMS\Event\DigitalAssetEvent;
use iikiti\CMS\Event\DigitalAssetEvents;
use iikiti\CMS\Event\PagePathsChangedEvent;
use iikiti\CMS\Event\UserDeactivatedEvent;
use iikiti\CMS\Pipeline\Runtime\AsyncPipelineDispatcher;
use iikiti\CMS\Plugin\External\Batch\ExternalPluginUpdateAvailableEvent;
use iikiti\CMS\Registry\SiteRegistry;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

final readonly class PipelineDomainEventBridge implements EventSubscriberInterface
{
	public function __construct(
		private AsyncPipelineDispatcher $dispatcher,
	) {
	}

	public static function getSubscribedEvents(): array
	{
		return [
			UserDeactivatedEvent::class => 'onUserDeactivated',
			PagePathsChangedEvent::class => 'onPagePathsChanged',
			DigitalAssetEvents::CREATED => 'onAssetUploaded',
			DigitalAssetEvents::PROCESSING_COMPLETED => 'onAssetProcessed',
			ExternalPluginUpdateAvailableEvent::class => 'onExternalPluginUpdateAvailable',
		];
	}

	public function onUserDeactivated(UserDeactivatedEvent $event): void
	{
		$siteId = $event->siteId ?? (SiteRegistry::hasCurrent() ? (int) SiteRegistry::getCurrent()->getId() : 0);
		$this->dispatcher->dispatch($siteId, 'core.user.deactivated', [
			'user' => ['id' => $event->user->getId(), 'source' => $event->source],
		]);
	}

	public function onPagePathsChanged(PagePathsChangedEvent $event): void
	{
		$this->dispatcher->dispatch($event->siteId, 'core.page.paths_changed', [
			'record' => ['changes' => $event->changes],
		]);
	}

	public function onAssetUploaded(DigitalAssetEvent $event): void
	{
		$siteId = SiteRegistry::hasCurrent() ? (int) SiteRegistry::getCurrent()->getId() : 0;
		$this->dispatcher->dispatch($siteId, 'core.asset.uploaded', [
			'asset' => ['id' => $event->getAsset()->getId()],
		]);
	}

	public function onAssetProcessed(DigitalAssetEvent $event): void
	{
		$siteId = SiteRegistry::hasCurrent() ? (int) SiteRegistry::getCurrent()->getId() : 0;
		$this->dispatcher->dispatch($siteId, 'core.asset.processed', [
			'asset' => ['id' => $event->getAsset()->getId()],
		]);
	}

	public function onExternalPluginUpdateAvailable(ExternalPluginUpdateAvailableEvent $event): void
	{
		$this->dispatcher->dispatch(0, 'core.plugin.external_update_available', [
			'record' => [
				'slug' => $event->slug,
				'currentVersion' => $event->currentVersion,
				'availableVersion' => $event->availableVersion,
				'availableRef' => $event->availableRef,
				'provider' => $event->provider,
				'repoUrl' => $event->repoUrl,
				'blockedMajorVersion' => $event->blockedMajorVersion,
			],
		]);
	}
}
