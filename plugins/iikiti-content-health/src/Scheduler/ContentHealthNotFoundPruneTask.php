<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentHealth\Scheduler;

use iikiti\Extension\ContentHealth\Service\InternalNotFoundMonitorService;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;

#[AsPeriodicTask('1 day', schedule: 'default')]
final readonly class ContentHealthNotFoundPruneTask
{
	public function __construct(
		private InternalNotFoundMonitorService $monitor,
	) {
	}

	public function __invoke(): void
	{
		$this->monitor->pruneExpired();
	}
}
