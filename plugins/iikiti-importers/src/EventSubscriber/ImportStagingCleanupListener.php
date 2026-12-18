<?php

declare(strict_types=1);

namespace iikiti\Extension\Importers\EventSubscriber;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Batch\BatchJobFinishedEvent;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Batch\BatchJob;
use iikiti\Extension\Importers\Entity\ImportRun;
use iikiti\Extension\Importers\Service\ImportCredentialVault;
use iikiti\Extension\Importers\Service\ImportStagingService;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Handles terminal BatchJobFinishedEvent for importer runs:
 * - Always deletes encrypted credentials from `import_run_credentials`.
 * - Immediately removes staging files on `STATUS_COMPLETED` and `STATUS_CANCELLED`.
 * - Retains staging files on `STATUS_FAILED` / `STATUS_COMPLETED_WITH_ERRORS` until
 *   `expires_at` (`iikiti:import:prune`) so `BatchManager::retryFailed()` still works.
 */
final readonly class ImportStagingCleanupListener implements EventSubscriberInterface
{
	public function __construct(
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
		private ImportCredentialVault $credentials,
		private ImportStagingService $staging,
		private ?AuditRecorder $auditRecorder = null,
	) {
	}

	#[\Override]
	public static function getSubscribedEvents(): array
	{
		return [
			BatchJobFinishedEvent::class => 'onBatchFinished',
		];
	}

	public function onBatchFinished(BatchJobFinishedEvent $event): void
	{
		$jobRow = $this->connection->fetchAssociative(
			$this->tableNames->qualifySql(
				'SELECT id, task_key, total_items, terminal_items, status '.
				'FROM batch_jobs WHERE id = :id LIMIT 1',
			),
			['id' => $event->jobId],
		);
		if (false === $jobRow || 'importers.import_run' !== ($jobRow['task_key'] ?? null)) {
			return;
		}

		$stateCounts = $this->connection->fetchAllKeyValue(
			$this->tableNames->qualifySql('SELECT state, COUNT(*) FROM batch_items WHERE batch_job_id = :id GROUP BY state'),
			['id' => $event->jobId],
		);

		$runRow = $this->connection->fetchAssociative(
			$this->tableNames->qualifySql('SELECT id, site_id, driver, staging_dir FROM import_runs WHERE batch_job_id = :jobId LIMIT 1'),
			['jobId' => $event->jobId],
		);
		if (false === $runRow) {
			return;
		}

		$runId = (int) $runRow['id'];
		$siteId = (int) $runRow['site_id'];
		$driver = (string) $runRow['driver'];
		$stagingDir = is_string($runRow['staging_dir'] ?? null) ? $runRow['staging_dir'] : null;

		// Always wipe transient remote credentials on any terminal status.
		$this->credentials->delete($runId);

		$terminalStatus = match ($event->status) {
			BatchJob::STATUS_COMPLETED => ImportRun::STATUS_COMPLETED,
			BatchJob::STATUS_COMPLETED_WITH_ERRORS => ImportRun::STATUS_COMPLETED_WITH_ERRORS,
			BatchJob::STATUS_CANCELLED => ImportRun::STATUS_CANCELLED,
			default => ImportRun::STATUS_FAILED,
		};

		// Retain staging on failed / partial runs so BatchManager::retryFailed() works.
		$nextStagingDir = $stagingDir;
		if (in_array($event->status, [BatchJob::STATUS_COMPLETED, BatchJob::STATUS_CANCELLED], true)) {
			$this->staging->cleanupRunDir($stagingDir);
			$nextStagingDir = null;
		}

		$report = [
			'batchStatus' => $event->status,
			'total' => (int) ($jobRow['total_items'] ?? 0),
			'succeeded' => (int) ($stateCounts['succeeded'] ?? 0),
			'failed' => (int) ($stateCounts['failed'] ?? 0),
			'skipped' => (int) ($stateCounts['skipped'] ?? 0),
			'stagingRetained' => null !== $nextStagingDir,
		];

		$this->connection->executeStatement(
			$this->tableNames->qualifySql(
				'UPDATE import_runs SET status = :status, staging_dir = :stagingDir, result_report = :report, updated_at = :now WHERE id = :id',
			),
			[
				'status' => $terminalStatus,
				'stagingDir' => $nextStagingDir,
				'report' => json_encode($report, JSON_THROW_ON_ERROR),
				'now' => new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->format('Y-m-d H:i:sP'),
				'id' => $runId,
			],
		);

		$this->auditRecorder?->record(
			sprintf('Import run #%d (%s) finished with status "%s"', $runId, $driver, $terminalStatus),
			'import_run_completed',
			'import_run',
			$runId,
			details: $report,
			actorType: 'system',
			siteId: $siteId,
		);
	}
}
