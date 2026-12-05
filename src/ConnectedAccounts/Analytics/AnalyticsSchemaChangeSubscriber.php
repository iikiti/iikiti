<?php

declare(strict_types=1);

namespace iikiti\CMS\ConnectedAccounts\Analytics;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Listens for analytics schema changes (e.g., new form analytics events or
 * custom parameters added) and immediately marks linked GA4/GTM accounts as
 * needing review so administrators are alerted to recheck/sync tags & metrics.
 */
final class AnalyticsSchemaChangeSubscriber implements EventSubscriberInterface
{
	public function __construct(
		private readonly ConnectedAccountAnalyticsSyncService $syncService,
	) {
	}

	#[\Override]
	public static function getSubscribedEvents(): array
	{
		return [
			AnalyticsSchemaChangedEvent::NAME => 'onSchemaChanged',
		];
	}

	public function onSchemaChanged(AnalyticsSchemaChangedEvent $event): void
	{
		$eventsSuffix = [] !== $event->changedEventNames ?
			' (events: '.implode(', ', $event->changedEventNames).')' :
			'';
		$message = sprintf(
			'%s%s — Please recheck and sync your Google Analytics / Google Tag Manager tags and custom definitions.',
			$event->reason,
			$eventsSuffix,
		);

		$this->syncService->markSiteNeedsReview($event->siteId, $message);
	}
}
