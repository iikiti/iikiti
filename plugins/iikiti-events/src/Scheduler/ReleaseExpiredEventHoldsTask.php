<?php

declare(strict_types=1);

namespace iikiti\Extension\Events\Scheduler;

use iikiti\Extension\Events\Service\CapacityHoldService;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;

#[AsPeriodicTask('2 minutes', schedule: 'default')]
final readonly class ReleaseExpiredEventHoldsTask
{
	public function __construct(
		private CapacityHoldService $holdService,
	) {
	}

	public function __invoke(): void
	{
		$this->holdService->releaseExpired();
	}
}
