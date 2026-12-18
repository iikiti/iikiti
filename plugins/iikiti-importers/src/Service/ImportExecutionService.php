<?php

declare(strict_types=1);

namespace iikiti\Extension\Importers\Service;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Batch\BatchManager;
use iikiti\CMS\Batch\BatchMessage;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Batch\BatchJob;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Profiler\ProfilerTimer;
use iikiti\Extension\Importers\Driver\ImporterDriverRegistry;
use iikiti\Extension\Importers\Dto\ImportMapping;
use iikiti\Extension\Importers\Dto\ImportOptions;
use iikiti\Extension\Importers\Dto\ImportSource;
use iikiti\Extension\Importers\Entity\ImportRun;
use Symfony\Component\Lock\LockFactory;

/**
 * Streams normalized records into protected `records.ndjson`, submits a DAG
 * BatchJob with compact (<1 KiB) offset messages, links `batch_job_id` via DBAL
 * after BatchManager's EM::clear(), and starts dispatch.
 */
final readonly class ImportExecutionService
{
	public function __construct(
		private ImporterDriverRegistry $drivers,
		private ImportStagingService $staging,
		private ImportSourceIdMapper $idMapper,
		private ImportCredentialVault $credentials,
		private BatchManager $batches,
		private EntityManagerInterface $entityManager,
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
		private LockFactory $lockFactory,
		private ?AuditRecorder $auditRecorder = null,
		private ?ProfilerTimer $profilerTimer = null,
	) {
	}

	/**
	 * @return array{runId: int, batchJobId: ?int, status: string, total: int}
	 */
	public function execute(ImportRun $run, User $actor, string $actorType = 'user'): array
	{
		$runId = $run->getId() ?? throw new \LogicException('ImportRun must be persisted before execution.');
		$siteId = $run->getSiteId();
		$actorId = (int) ($actor->getId() ?? throw new \LogicException('Acting user must have a persistent ID.'));

		if (in_array($run->getStatus(), [ImportRun::STATUS_QUEUED, ImportRun::STATUS_RUNNING], true)) {
			throw new \DomainException('This import run is already queued or running.', 409);
		}
		$stagingDir = $run->getStagingDir();
		if (null === $stagingDir || '' === $stagingDir) {
			throw new \InvalidArgumentException('Import run staging directory is no longer available.');
		}

		$lock = $this->lockFactory->createLock('iikiti_importer_execute_'.$siteId, 60.0);
		if (!$lock->acquire(false)) {
			throw new \DomainException('Another import run is currently being queued for this site.', 409);
		}

		try {
			$callback = function () use ($run, $runId, $siteId, $actorId, $actorType, $stagingDir): array {
				$driver = $this->drivers->get($run->getDriver());
				$mapping = ImportMapping::fromArray($run->getMappingConfig());
				$options = ImportOptions::fromArray($run->getOptionsConfig());
				$authHeader = $this->credentials->get($siteId, $runId);
				$source = $this->buildSource($run, $stagingDir, $authHeader);

				$descriptors = $this->staging->writeRecordsNdjson($stagingDir, $driver->streamRecords($source, $mapping, $options));
				$total = count($descriptors);

				// Handle 0-item runs directly without submitting an empty BatchJob.
				if (0 === $total) {
					$this->credentials->delete($runId);
					$this->staging->cleanupRunDir($stagingDir);
					$this->connection->executeStatement(
						$this->tableNames->qualifySql(
							'UPDATE import_runs SET status = :status, staging_dir = NULL, result_report = :report, updated_at = :now WHERE id = :id',
						),
						[
							'status' => ImportRun::STATUS_COMPLETED,
							'report' => json_encode(['total' => 0, 'message' => 'No matching records to import.'], JSON_THROW_ON_ERROR),
							'now' => new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->format('Y-m-d H:i:sP'),
							'id' => $runId,
						],
					);
					$this->auditRecorder?->record(
						sprintf('Completed empty import run #%d (%s)', $runId, $run->getDriver()),
						'import_run_completed',
						'import_run',
						$runId,
						details: ['driver' => $run->getDriver(), 'total' => 0],
						actorType: $actorType,
						siteId: $siteId,
					);

					return ['runId' => $runId, 'batchJobId' => null, 'status' => ImportRun::STATUS_COMPLETED, 'total' => 0];
				}

				$sourceInstanceId = $this->idMapper->sourceInstanceId($run->getDriver(), $run->getSourceFingerprint());
				// Defense-in-depth: deduplicate descriptors by messageKey so BatchManager::submit() never hits unique key violations.
				$uniqueDescriptors = [];
				foreach ($descriptors as $d) {
					if (!isset($uniqueDescriptors[$d['messageKey']])) {
						$uniqueDescriptors[$d['messageKey']] = $d;
					}
				}
				$descriptors = array_values($uniqueDescriptors);
				$total = count($descriptors);
				$knownKeys = [];
				foreach ($descriptors as $d) {
					$knownKeys[$d['messageKey']] = true;
				}

				$idMapper = $this->idMapper;
				$messages = (static function () use ($descriptors, $knownKeys, $runId, $siteId, $sourceInstanceId, $idMapper): \Generator {
					foreach ($descriptors as $d) {
						$deps = array_values(array_filter(
							$d['dependsOnKeys'],
							static fn (string $k): bool => isset($knownKeys[$k]) && $k !== $d['messageKey'],
						));
						yield new BatchMessage(
							key: $d['messageKey'],
							type: 'importers.import_record',
							payload: [
								'runId' => $runId,
								'siteId' => $siteId,
								'sourceInstanceId' => $sourceInstanceId,
								'offset' => $d['offset'],
								'length' => $d['length'],
								'kind' => $d['kind'],
								'sourceId' => $d['sourceId'],
							],
							summary: $d['summary'],
							idempotencyKey: $idMapper->idempotencyKey($runId, $d['kind'], $d['sourceId']),
							dependsOn: $deps,
						);
					}
				})();

				$configuration = [
					'importerRun' => [
						'runId' => $runId,
						'siteId' => $siteId,
						'driver' => $run->getDriver(),
						'sourceFingerprint' => $run->getSourceFingerprint(),
						'sourceInstanceId' => $sourceInstanceId,
					],
				];

				$job = $this->batches->submit(
					name: sprintf('Import (%s): %s', $run->getDriver(), $run->getSourceLabel()),
					messages: $messages,
					taskKey: 'importers.import_run',
					siteId: $siteId,
					createdByUserId: $actorId,
					maxAttempts: 3,
					configuration: $configuration,
					deferDispatch: true,
				);
				$jobId = (int) ($job->getId() ?? throw new \LogicException('Submitted import batch job has no ID.'));

				// Update via DBAL because BatchManager::submit() calls EntityManager::clear().
				$this->connection->executeStatement(
					$this->tableNames->qualifySql(
						'UPDATE import_runs SET batch_job_id = :jobId, status = :status, updated_at = :now WHERE id = :id',
					),
					[
						'jobId' => $jobId,
						'status' => ImportRun::STATUS_QUEUED,
						'now' => new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->format('Y-m-d H:i:sP'),
						'id' => $runId,
					],
				);

				if (!$this->batches->start($jobId)) {
					$this->batches->cancel($jobId);
					throw new \RuntimeException('Failed to start import batch job.');
				}

				$this->auditRecorder?->record(
					sprintf('Started import run #%d (%s, %d items) as batch job #%d', $runId, $run->getDriver(), $total, $jobId),
					'import_run_started',
					'import_run',
					$runId,
					details: ['driver' => $run->getDriver(), 'batchJobId' => $jobId, 'total' => $total],
					actorType: $actorType,
					siteId: $siteId,
				);

				return [
					'runId' => $runId,
					'batchJobId' => $jobId,
					'status' => ImportRun::STATUS_QUEUED,
					'total' => $total,
				];
			};

			return null !== $this->profilerTimer ?
				$this->profilerTimer->measure('iikiti.importers.execute', $callback, 'importers') :
				$callback();
		} finally {
			$lock->release();
		}
	}

	public function cancel(ImportRun $run, string $actorType = 'user'): void
	{
		$runId = $run->getId() ?? 0;
		$siteId = $run->getSiteId();
		$jobId = $run->getBatchJobId();
		if (null !== $jobId && $jobId > 0) {
			$this->batches->cancel($jobId);
		}
		$this->credentials->delete($runId);
		$this->staging->cleanupRunDir($run->getStagingDir());
		$this->connection->executeStatement(
			$this->tableNames->qualifySql('UPDATE import_runs SET status = :status, staging_dir = NULL, updated_at = :now WHERE id = :id'),
			[
				'status' => ImportRun::STATUS_CANCELLED,
				'now' => new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->format('Y-m-d H:i:sP'),
				'id' => $runId,
			],
		);
		$this->entityManager->clear();
		$this->auditRecorder?->record(
			sprintf('Cancelled import run #%d', $runId),
			'import_run_cancelled',
			'import_run',
			$runId,
			actorType: $actorType,
			siteId: $siteId,
		);
	}

	public function buildSource(ImportRun $run, string $stagingDir, #[\SensitiveParameter] ?string $authHeader): ImportSource
	{
		$options = $run->getOptionsConfig();
		$remoteConfig = is_array($options['remoteConfig'] ?? null) ? $options['remoteConfig'] : [];
		$remoteBaseUrl = is_string($options['remoteBaseUrl'] ?? null) ? $options['remoteBaseUrl'] : null;

		$primaryFilePath = null;
		$extractedDir = null;
		if ('upload' === $run->getInputMode()) {
			$matches = glob(rtrim($stagingDir, '/').'/source.*');
			if (is_array($matches) && [] !== $matches) {
				$primaryFilePath = $matches[0];
			}
			$candidateExtracted = rtrim($stagingDir, '/').'/extracted';
			if (is_dir($candidateExtracted)) {
				$extractedDir = $candidateExtracted;
			}
		}

		return new ImportSource(
			inputMode: $run->getInputMode(),
			stagingDir: $stagingDir,
			primaryFilePath: $primaryFilePath,
			extractedDir: $extractedDir,
			remoteBaseUrl: $remoteBaseUrl,
			remoteConfig: $remoteConfig,
			runId: $run->getId(),
			authHeader: $authHeader,
		);
	}
}
