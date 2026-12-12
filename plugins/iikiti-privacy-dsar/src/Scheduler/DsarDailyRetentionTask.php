<?php

declare(strict_types=1);

namespace iikiti\Extension\PrivacyDsar\Scheduler;

use iikiti\Extension\PrivacyDsar\Service\PrivacyDsarSettings;
use iikiti\Extension\PrivacyDsar\Service\RetentionPolicyRunner;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;

#[AsPeriodicTask('1 day', schedule: 'default')]
final readonly class DsarDailyRetentionTask
{
	public function __construct(
		private RetentionPolicyRunner $runner,
		private PrivacyDsarSettings $settings,
	) {
	}

	public function __invoke(): void
	{
		if ($this->settings->isAutoRetentionScheduleEnabled()) {
			$this->runner->run(siteId: 0, dryRun: false, triggerType: 'scheduled');

			return;
		}

		// Always purge expired DSAR export ZIP artifacts even when automated policy pruning is off.
		$this->runner->purgeExpiredExports(false);
	}
}
