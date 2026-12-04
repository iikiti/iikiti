<?php

declare(strict_types=1);

namespace iikiti\Extension\Redirects\EventSubscriber;

use iikiti\CMS\Event\SiteTransferTableRowImportedEvent;
use iikiti\Extension\Redirects\Service\RedirectRuleCache;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

final readonly class SiteTransferCacheInvalidationSubscriber implements EventSubscriberInterface
{
	public function __construct(
		private RedirectRuleCache $cache,
	) {
	}

	#[\Override]
	public static function getSubscribedEvents(): array
	{
		return [
			SiteTransferTableRowImportedEvent::class => 'onTableRowImported',
		];
	}

	public function onTableRowImported(SiteTransferTableRowImportedEvent $event): void
	{
		if ('redirect_rules' === $event->tableName && $event->targetSiteId > 0) {
			$this->cache->invalidateSite($event->targetSiteId);
		}
	}
}
