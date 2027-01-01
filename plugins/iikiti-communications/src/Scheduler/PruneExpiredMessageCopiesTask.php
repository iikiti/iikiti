<?php

declare(strict_types=1);

namespace iikiti\Extension\Communications\Scheduler;

use iikiti\Extension\Communications\Privacy\CommunicationsDataSubjectContributor;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;

#[AsPeriodicTask('1 hour', schedule: 'default')]
final readonly class PruneExpiredMessageCopiesTask
{
	public function __construct(
		private CommunicationsDataSubjectContributor $contributor,
	) {
	}

	public function __invoke(): void
	{
		$this->contributor->pruneExpiredMessageCopies();
	}
}
