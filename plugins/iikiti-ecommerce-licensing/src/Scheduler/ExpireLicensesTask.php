<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceLicensing\Scheduler;

use iikiti\Extension\EcommerceLicensing\Service\LicenseLifecycleService;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;

#[AsPeriodicTask('15 minutes', schedule: 'default')]
final readonly class ExpireLicensesTask
{
	public function __construct(
		private LicenseLifecycleService $lifecycleService,
	) {
	}

	public function __invoke(): void
	{
		$this->lifecycleService->expireElapsedBatch();
	}
}
