<?php

declare(strict_types=1);

namespace iikiti\CMS\ConnectedAccounts\Analytics;

use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;

/**
 * Runs once per day to inspect all linked GA4 and GTM accounts for schema drift
 * (missing custom dimensions, custom metrics, variables, triggers, or tags).
 */
#[AsPeriodicTask(frequency: '1 day')]
final class DailyConnectedAccountSyncTask
{
	public function __construct(
		private readonly ConnectedAccountAnalyticsSyncService $syncService,
	) {
	}

	public function __invoke(): void
	{
		$this->syncService->checkAllSiteLinks();
	}
}
