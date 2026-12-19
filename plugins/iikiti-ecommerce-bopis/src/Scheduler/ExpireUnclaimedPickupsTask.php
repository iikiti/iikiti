<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceBopis\Scheduler;

use iikiti\Extension\EcommerceBopis\Service\PickupLifecycleService;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;

#[AsPeriodicTask('15 minutes', schedule: 'default')]
final readonly class ExpireUnclaimedPickupsTask
{
	public function __construct(
		private PickupLifecycleService $pickupLifecycleService,
	) {
	}

	public function __invoke(): void
	{
		$this->pickupLifecycleService->expireUnclaimed();
	}
}
