<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceInventory\Scheduler;

use iikiti\Extension\EcommerceInventory\Service\InventoryReservationService;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;

#[AsPeriodicTask('2 minutes', schedule: 'default')]
final class ReleaseExpiredReservationsTask
{
	public function __construct(
		private readonly InventoryReservationService $reservationService,
	) {
	}

	public function __invoke(): void
	{
		$this->reservationService->releaseExpired();
	}
}
