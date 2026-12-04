<?php

declare(strict_types=1);

namespace iikiti\Extension\Redirects\EventSubscriber;

use iikiti\CMS\Event\PagePathsChangedEvent;
use iikiti\Extension\Redirects\Service\RedirectManager;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Automatically creates/flattens 301 redirects whenever a Page's slug or
 * hierarchical path changes.
 */
final readonly class PagePathChangedSubscriber implements EventSubscriberInterface
{
	public function __construct(
		private RedirectManager $redirectManager,
		private ?LoggerInterface $logger = null,
	) {
	}

	#[\Override]
	public static function getSubscribedEvents(): array
	{
		return [
			PagePathsChangedEvent::class => 'onPagePathsChanged',
		];
	}

	public function onPagePathsChanged(PagePathsChangedEvent $event): void
	{
		try {
			$this->redirectManager->handlePagePathsChanged($event->siteId, $event->changes);
		} catch (\Throwable $e) {
			$this->logger?->error('Failed to auto-create redirects after page path change.', [
				'siteId' => $event->siteId,
				'error' => $e->getMessage(),
			]);
		}
	}
}
