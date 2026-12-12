<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\SchemaEvolution;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Batch\BatchMessage;
use iikiti\CMS\Batch\BatchMessageContext;
use iikiti\CMS\Batch\BatchMessageHandlerInterface;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;

final readonly class SchemaBackupPruneBatchHandler implements BatchMessageHandlerInterface
{
	public function __construct(
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
		private ?SchemaEvolutionSettingsResolver $settingsResolver = null,
	) {
	}

	#[\Override]
	public function getType(): string
	{
		return SchemaBackupPruneTaskProvider::MESSAGE_TYPE;
	}

	#[\Override]
	public function handle(BatchMessage $message, BatchMessageContext $context): void
	{
		$defaultDays = $this->settingsResolver?->getBackupRetentionDays() ?? SchemaBackupPruneTaskProvider::DEFAULT_RETENTION_DAYS;
		$days = max(1, (int) ($message->payload['retentionDays'] ?? $defaultDays));
		$prunedRuns = $this->pruneOlderThan($days);
		$context->report(sprintf('Pruned schema migration backups for %d run(s) older than %d days.', $prunedRuns, $days));
	}

	public function pruneOlderThan(int $retentionDays): int
	{
		$cutoff = new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->
			modify(sprintf('-%d days', max(1, $retentionDays)))->
			format('Y-m-d H:i:sP');

		$migrationsTable = $this->tableNames->resolve('content_type_schema_migrations');
		$valuesTable = $this->tableNames->resolve('content_type_schema_migration_values');

		$runIds = $this->connection->fetchFirstColumn(
			sprintf(
				"SELECT id FROM %s
				 WHERE status IN ('completed', 'completed_with_followups', 'failed', 'cancelled')
				   AND pruned_at IS NULL
				   AND completed_at IS NOT NULL
				   AND completed_at < :cutoff",
				$migrationsTable,
			),
			['cutoff' => $cutoff],
		);

		if ([] === $runIds) {
			return 0;
		}

		$ids = array_map(static fn (mixed $v): int => (int) $v, $runIds);
		$placeholders = implode(',', array_fill(0, count($ids), '?'));

		$this->connection->transactional(function () use ($migrationsTable, $valuesTable, $placeholders, $ids): void {
			$this->connection->executeStatement(
				sprintf('DELETE FROM %s WHERE run_id IN (%s)', $valuesTable, $placeholders),
				$ids,
			);
			$this->connection->executeStatement(
				sprintf('UPDATE %s SET pruned_at = NOW() WHERE id IN (%s)', $migrationsTable, $placeholders),
				$ids,
			);
		});

		return count($ids);
	}
}
