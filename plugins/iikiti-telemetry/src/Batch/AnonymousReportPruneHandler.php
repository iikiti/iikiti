<?php

declare(strict_types=1);

namespace iikiti\Extension\Telemetry\Batch;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Batch\BatchMessage;
use iikiti\CMS\Batch\BatchMessageContext;
use iikiti\CMS\Batch\BatchMessageHandlerInterface;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\NativeClock;

final readonly class AnonymousReportPruneHandler implements BatchMessageHandlerInterface
{
	public const string TYPE = 'telemetry.prune_rollups';
	public const int RETENTION_DAYS = 14;

	public function __construct(
		private ?Connection $connection = null,
		private ClockInterface $clock = new NativeClock(),
		private ?DatabaseTableNameResolver $tableResolver = null,
	) {
	}

	public function getType(): string
	{
		return self::TYPE;
	}

	public function handle(BatchMessage $message, BatchMessageContext $context): void
	{
		$deleted = $this->pruneRollups();
		$context->report(sprintf('Pruned %d telemetry daily rollup rows.', $deleted));
	}

	public function pruneRollups(): int
	{
		if (null === $this->connection) {
			return 0;
		}

		$cutoff = $this->clock->now()->modify(sprintf('-%d days', self::RETENTION_DAYS))->format('Y-m-d');
		$table = $this->tableResolver?->resolve('telemetry_daily_rollups') ?? 'telemetry_daily_rollups';

		$deleted = (int) $this->connection->executeStatement(
			sprintf('DELETE FROM %s WHERE bucket_date < :cutoff', $table),
			['cutoff' => $cutoff],
		);

		try {
			$queryTable = $this->tableResolver?->resolve('telemetry_query_pattern_rollups') ?? 'telemetry_query_pattern_rollups';
			$deleted += (int) $this->connection->executeStatement(
				sprintf('DELETE FROM %s WHERE bucket_date < :cutoff', $queryTable),
				['cutoff' => $cutoff],
			);
		} catch (\Throwable) {
			// Table may not exist yet before migration runs.
		}

		return $deleted;
	}
}
