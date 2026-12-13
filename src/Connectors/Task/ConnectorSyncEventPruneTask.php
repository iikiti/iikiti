<?php

declare(strict_types=1);

namespace iikiti\CMS\Connectors\Task;

use iikiti\CMS\Repository\ConnectorSyncEventRepository;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;

#[AsPeriodicTask(frequency: '1 day')]
final readonly class ConnectorSyncEventPruneTask
{
	private const RETENTION_DAYS = 90;

	public function __construct(
		private ConnectorSyncEventRepository $syncEvents,
	) {
	}

	public function __invoke(): int
	{
		$cutoff = new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->modify(sprintf('-%d days', self::RETENTION_DAYS));

		return $this->syncEvents->pruneOlderThan($cutoff);
	}
}
