<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\SchemaEvolution;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Batch\BatchManager;
use iikiti\CMS\Batch\BatchMessage;
use iikiti\CMS\Content\SchemaEvolution\Reference\SchemaReferenceProviderInterface;
use iikiti\CMS\Content\SchemaEvolution\Reference\SchemaReferenceRewriterInterface;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\ContentTypeDefinition;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Web\CustomContent\CustomContentEntryValidator;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * API-first facade for ContentTypeDefinition schema evolution:
 * dry-run impact analysis, fail-closed apply (sync or batch), history, cancel,
 * restore, repair, and unlock.
 */
final readonly class ContentTypeSchemaEvolutionService
{
	/**
	 * @param iterable<SchemaReferenceProviderInterface> $referenceProviders
	 */
	public function __construct(
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
		private CustomContentEntryValidator $validator,
		private SchemaImpactAnalyzer $analyzer,
		private ImpactTokenSigner $tokenSigner,
		private SchemaMigrationExecutor $executor,
		private SchemaWriteLock $writeLock,
		private ?BatchManager $batchManager = null,
		private ?AuditRecorder $auditRecorder = null,
		#[AutowireIterator('iikiti.content_schema.reference_provider')]
		private iterable $referenceProviders = [],
	) {
	}

	/**
	 * @param array<int|string, mixed> $rawFields
	 * @param array<int|string, mixed> $rawOperations
	 */
	public function dryRun(
		ContentTypeDefinition $ct,
		array $rawFields,
		array $rawOperations,
		int $userId,
		?int $expectedSchemaVersion = null,
		string $rewriteReferences = SchemaReferenceRewriterInterface::MODE_NONE,
	): SchemaImpactReport {
		if (null !== $expectedSchemaVersion && $expectedSchemaVersion !== $ct->getSchemaVersion()) {
			throw new \DomainException(sprintf('schema_version_conflict: expected v%d, current is v%d.', $expectedSchemaVersion, $ct->getSchemaVersion()));
		}
		if (!in_array($rewriteReferences, SchemaReferenceRewriterInterface::MODES, true)) {
			throw new \InvalidArgumentException(sprintf('Unsupported rewriteReferences mode "%s".', $rewriteReferences));
		}

		$operations = FieldMigrationOperation::parseList($rawOperations);
		$normalizedFields = $this->appendLegacyShadowFields($ct, $this->applyDeprecationVersions($ct, $this->validator->validateAndNormalizeSchema($rawFields)), $operations);

		return $this->analyzer->analyze($ct, $normalizedFields, $operations, $userId, null, $rewriteReferences);
	}

	/**
	 * Applies a schema change with fail-closed impact-token and optimistic-concurrency checks.
	 *
	 * @param array<int|string, mixed> $rawFields
	 * @param array<int|string, mixed> $rawOperations
	 *
	 * @return array{
	 *   mode: 'noop'|'sync'|'batch'|'confirmation_required',
	 *   report?: SchemaImpactReport,
	 *   run?: array<string, mixed>,
	 *   runId?: int,
	 *   batchJobId?: int
	 * }
	 */
	public function apply(
		ContentTypeDefinition $ct,
		array $rawFields,
		array $rawOperations,
		int $expectedSchemaVersion,
		?string $impactToken,
		int $actorId,
		string $actorType = 'user',
		string $rewriteReferences = SchemaReferenceRewriterInterface::MODE_NONE,
		?User $actorUser = null,
	): array {
		if ($expectedSchemaVersion !== $ct->getSchemaVersion()) {
			throw new \DomainException(sprintf('schema_version_conflict: expected v%d, current is v%d.', $expectedSchemaVersion, $ct->getSchemaVersion()));
		}
		if (!in_array($rewriteReferences, SchemaReferenceRewriterInterface::MODES, true)) {
			throw new \InvalidArgumentException(sprintf('Unsupported rewriteReferences mode "%s".', $rewriteReferences));
		}

		$activeRunId = $this->writeLock->findActiveRunIdForContentType((int) $ct->getId());
		if (null !== $activeRunId) {
			throw new ContentTypeSchemaLockedException($ct->getSlug(), $activeRunId);
		}

		$operations = FieldMigrationOperation::parseList($rawOperations);
		$normalizedFields = $this->appendLegacyShadowFields($ct, $this->applyDeprecationVersions($ct, $this->validator->validateAndNormalizeSchema($rawFields)), $operations);

		if ($normalizedFields === $ct->getFieldSchema() && [] === $operations) {
			return ['mode' => 'noop'];
		}

		$report = $this->analyzer->analyze($ct, $normalizedFields, $operations, $actorId, null, $rewriteReferences);

		if ($report->requiresConfirmation) {
			$valid = null !== $impactToken && '' !== $impactToken && $this->tokenSigner->verify(
				token: $impactToken,
				contentTypeId: (int) $ct->getId(),
				siteScope: (int) $ct->getSiteId(),
				expectedSchemaVersion: $expectedSchemaVersion,
				normalizedSchema: $normalizedFields,
				operations: $operations,
				userId: $actorId,
				rewriteReferences: $rewriteReferences,
			);
			if (!$valid) {
				return [
					'mode' => 'confirmation_required',
					'report' => $report,
				];
			}
		}

		$fromVersion = $ct->getSchemaVersion();
		$toVersion = $fromVersion + 1;

		// Dispatch via Batch if above sync value threshold and BatchManager is available.
		if ($report->estimatedAffectedValues > $this->executor->getSyncValueThreshold() && null !== $this->batchManager) {
			$allEntryIds = $this->executor->fetchAllEntryIds($ct);
			$runId = $this->executor->startRun($ct, $normalizedFields, $operations, $actorId, $actorType);
			$opsArray = array_map(static fn (FieldMigrationOperation $op): array => $op->toArray(), $operations);

			$messages = [];
			$chunks = array_chunk($allEntryIds, SchemaMigrationExecutor::STAGE_CHUNK_SIZE);
			$stageKeys = [];
			foreach ($chunks as $idx => $chunk) {
				$key = sprintf('stage-%d', $idx);
				$stageKeys[] = $key;
				$messages[] = new BatchMessage(
					$key,
					SchemaMigrationBatchHandler::MESSAGE_TYPE,
					[
						'phase' => 'stage',
						'runId' => $runId,
						'contentTypeId' => (int) $ct->getId(),
						'currentSchema' => $ct->getFieldSchema(),
						'proposedSchema' => $normalizedFields,
						'operations' => $opsArray,
						'entryIds' => $chunk,
						'actorId' => $actorId,
						'actorType' => $actorType,
					],
					sprintf('Stage schema migration #%d chunk %d/%d', $runId, $idx + 1, count($chunks)),
					sprintf('ct-schema:%d:stage:%d', $runId, $idx),
				);
			}
			$messages[] = new BatchMessage(
				'finalize',
				SchemaMigrationBatchHandler::MESSAGE_TYPE,
				[
					'phase' => 'finalize',
					'runId' => $runId,
					'contentTypeId' => (int) $ct->getId(),
					'proposedSchema' => $normalizedFields,
					'operations' => $opsArray,
					'totalEntries' => count($allEntryIds),
					'actorId' => $actorId,
					'actorType' => $actorType,
					'rewriteReferences' => $rewriteReferences,
				],
				sprintf('Finalize schema migration #%d', $runId),
				sprintf('ct-schema:%d:finalize', $runId),
				$stageKeys,
			);

			$job = $this->batchManager->submit(
				name: sprintf('Schema migration: %s (v%d → v%d)', $ct->getSlug(), $fromVersion, $toVersion),
				messages: $messages,
				siteId: (int) $ct->getSiteId(),
			);
			$batchJobId = (int) $job->getId();
			$this->connection->executeStatement(
				sprintf('UPDATE %s SET batch_job_id = :jobId WHERE id = :runId', $this->tableNames->resolve('content_type_schema_migrations')),
				['jobId' => $batchJobId, 'runId' => $runId],
			);

			$bypassedGrace = $this->hasActiveBypassGracePeriod($operations);
			$this->auditRecorder?->record(
				summary: sprintf('Queued schema migration #%d for "%s" (v%d → v%d).', $runId, $ct->getSlug(), $fromVersion, $toVersion),
				action: 'updated',
				objectType: 'ContentTypeDefinition',
				objectId: (int) $ct->getId(),
				details: [
					'runId' => $runId,
					'batchJobId' => $batchJobId,
					'fromVersion' => $fromVersion,
					'toVersion' => $toVersion,
					'changeCount' => count($report->changes),
					'bypassedGracePeriod' => $bypassedGrace,
					'rewriteReferences' => $rewriteReferences,
				],
				siteId: (int) $ct->getSiteId(),
				actorType: $actorType,
			);

			return [
				'mode' => 'batch',
				'runId' => $runId,
				'batchJobId' => $batchJobId,
			];
		}

		$run = $this->executor->executeSync($ct, $normalizedFields, $operations, $actorId, $actorType);

		// Post-finalize opt-in reference rewriting (blocks + Forms mappings).
		if (SchemaReferenceRewriterInterface::MODE_NONE !== $rewriteReferences) {
			$rewriteResults = [];
			$runId = (int) ($run['runId'] ?? 0);
			foreach ($this->referenceProviders as $provider) {
				if ($provider instanceof SchemaReferenceRewriterInterface) {
					$rewriteResults[$provider->getKey()] = $provider->rewriteReferences($ct, $operations, $rewriteReferences, $actorUser, $runId);
				}
			}
			$run['rewriteResults'] = $rewriteResults;
		}

		$bypassedGrace = $this->hasActiveBypassGracePeriod($operations);
		$this->auditRecorder?->record(
			summary: sprintf('Updated schema for content type "%s" (v%d → v%d).', $ct->getSlug(), $fromVersion, $toVersion),
			action: 'updated',
			objectType: 'ContentTypeDefinition',
			objectId: (int) $ct->getId(),
			details: [
				'fromVersion' => $fromVersion,
				'toVersion' => $toVersion,
				'changeCount' => count($report->changes),
				'changeKinds' => array_map(static fn (FieldChange $c): string => $c->kind, $report->changes),
				'bypassedGracePeriod' => $bypassedGrace,
				'rewriteReferences' => $rewriteReferences,
			],
			siteId: (int) $ct->getSiteId(),
			actorType: $actorType,
		);

		return [
			'mode' => 'sync',
			'run' => $run,
		];
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	public function listRuns(int $contentTypeId, int $limit = 50): array
	{
		$table = $this->tableNames->resolve('content_type_schema_migrations');
		$rows = $this->connection->fetchAllAssociative(
			sprintf('SELECT id, content_type_id, site_id, content_type_slug, from_version, to_version, status, actor_id, actor_type, batch_job_id, affected_entries, affected_values, failed_values, error_message, followup_state, pruned_at, created_at, completed_at FROM %s WHERE content_type_id = :ctId ORDER BY created_at DESC LIMIT %d', $table, max(1, min(100, $limit))),
			['ctId' => $contentTypeId],
		);

		return array_map(static fn (array $r): array => self::formatRunRow($r), $rows);
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public function getRun(int $contentTypeId, int $runId): ?array
	{
		$table = $this->tableNames->resolve('content_type_schema_migrations');
		$row = $this->connection->fetchAssociative(
			sprintf('SELECT * FROM %s WHERE id = :runId AND content_type_id = :ctId', $table),
			['runId' => $runId, 'ctId' => $contentTypeId],
		);

		return false === $row ? null : self::formatRunRow($row);
	}

	public function cancel(ContentTypeDefinition $ct, int $runId, int $actorId, string $actorType = 'user'): void
	{
		$run = $this->getRun((int) $ct->getId(), $runId);
		if (null === $run) {
			throw new \InvalidArgumentException(sprintf('Schema migration run #%d not found.', $runId));
		}
		if (null !== $run['batchJobId'] && null !== $this->batchManager) {
			$this->batchManager->cancel((int) $run['batchJobId']);
		}
		$this->executor->cancelRun($runId, $ct, $actorId, $actorType);
	}

	/**
	 * @return array<string, mixed>
	 */
	public function restore(
		ContentTypeDefinition $ct,
		int $runId,
		int $actorId,
		string $actorType = 'user',
		?string $impactToken = null,
		bool $skipConfirmation = false,
	): array {
		// Validate ownership and restorability BEFORE issuing any confirmation token or counting modifications.
		$run = $this->getRun((int) $ct->getId(), $runId);
		if (null === $run) {
			throw new \InvalidArgumentException(sprintf('Schema migration run #%d not found.', $runId));
		}
		if (!in_array($run['status'], ['completed', 'completed_with_followups'], true)) {
			throw new \DomainException(sprintf('Schema migration run #%d cannot be restored from status "%s".', $runId, (string) $run['status']));
		}
		if (null !== $run['prunedAt']) {
			throw new \DomainException(sprintf('Schema migration run #%d backup values have been pruned and cannot be restored.', $runId));
		}
		if ($ct->getSchemaVersion() !== (int) $run['toVersion']) {
			throw new \DomainException(sprintf('Cannot restore run #%d: current schemaVersion (%d) does not match run to_version (%d).', $runId, $ct->getSchemaVersion(), (int) $run['toVersion']));
		}

		$modifiedSince = $this->executor->countModifiedSinceRun($runId, $ct);
		$restoreOps = [new FieldMigrationOperation(type: FieldMigrationOperation::TYPE_UNDEPRECATE, field: 'restore_run_'.$runId)];

		if (!$skipConfirmation) {
			$valid = null !== $impactToken && '' !== $impactToken && $this->tokenSigner->verify(
				token: $impactToken,
				contentTypeId: (int) $ct->getId(),
				siteScope: (int) $ct->getSiteId(),
				expectedSchemaVersion: $ct->getSchemaVersion(),
				normalizedSchema: $ct->getFieldSchema(),
				operations: $restoreOps,
				userId: $actorId,
			);
			if (!$valid) {
				$token = $this->tokenSigner->sign(
					contentTypeId: (int) $ct->getId(),
					siteScope: (int) $ct->getSiteId(),
					expectedSchemaVersion: $ct->getSchemaVersion(),
					normalizedSchema: $ct->getFieldSchema(),
					operations: $restoreOps,
					userId: $actorId,
				);

				return [
					'mode' => 'confirmation_required',
					'runId' => $runId,
					'modifiedSinceRun' => $modifiedSince,
					'impactToken' => $token,
				];
			}
		}

		$res = $this->executor->restoreRun($runId, $ct, $actorId, $actorType);
		$res['mode'] = 'restored';
		$res['modifiedSinceRun'] = $modifiedSince;

		return $res;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function repair(ContentTypeDefinition $ct, int $runId): array
	{
		return $this->executor->repairRun($runId, $ct);
	}

	public function unlock(ContentTypeDefinition $ct, int $actorId, string $actorType = 'user'): ?int
	{
		return $this->executor->unlock($ct, $actorId, $actorType);
	}

	/**
	 * @param array<int|string, mixed> $rawOperations
	 */
	public static function containsDestructiveOp(array $rawOperations): bool
	{
		foreach ($rawOperations as $op) {
			if (!is_array($op)) {
				continue;
			}
			$type = strtolower(trim((string) ($op['type'] ?? '')));
			if (FieldMigrationOperation::TYPE_DROP === $type || (bool) ($op['purgeOrphans'] ?? false)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param array<int|string, mixed> $rawOperations
	 */
	public static function containsBypassGracePeriodOp(array $rawOperations): bool
	{
		foreach ($rawOperations as $op) {
			if (is_array($op) && (bool) ($op['bypassGracePeriod'] ?? false)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Stamps `deprecatedInVersion` and `deprecatedAt` on newly deprecated fields.
	 *
	 * @param list<array<string, mixed>> $proposed
	 *
	 * @return list<array<string, mixed>>
	 */
	private function applyDeprecationVersions(ContentTypeDefinition $ct, array $proposed): array
	{
		$currentByName = [];
		foreach ($ct->getFieldSchema() as $f) {
			$currentByName[(string) $f['name']] = $f;
		}
		$nextVersion = $ct->getSchemaVersion() + 1;
		$nowIso = new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM);

		foreach ($proposed as $idx => $field) {
			$name = (string) ($field['name'] ?? '');
			$isDep = (bool) ($field['deprecated'] ?? false);
			if ($isDep) {
				$prevDep = (bool) ($currentByName[$name]['deprecated'] ?? false);
				$prevVer = $currentByName[$name]['deprecatedInVersion'] ?? null;
				$prevAt = $currentByName[$name]['deprecatedAt'] ?? null;
				$proposed[$idx]['deprecatedInVersion'] = $prevDep && is_numeric($prevVer) ? (int) $prevVer : $nextVersion;
				$proposed[$idx]['deprecatedAt'] = $prevDep && is_string($prevAt) && '' !== $prevAt ? $prevAt : $nowIso;
			} else {
				$proposed[$idx]['deprecatedInVersion'] = null;
				$proposed[$idx]['deprecatedAt'] = null;
			}
		}

		return $proposed;
	}

	/**
	 * Deterministically appends deprecated `<field>__legacy` shadow field definitions
	 * for `onFailure=keep` coerce operations so schemaHash is stable across dry-run and apply.
	 *
	 * @param list<array<string, mixed>>    $proposed
	 * @param list<FieldMigrationOperation> $operations
	 *
	 * @return list<array<string, mixed>>
	 */
	private function appendLegacyShadowFields(ContentTypeDefinition $ct, array $proposed, array $operations): array
	{
		$currentByName = [];
		foreach ($ct->getFieldSchema() as $f) {
			$currentByName[(string) $f['name']] = $f;
		}
		$proposedNames = [];
		foreach ($proposed as $f) {
			$proposedNames[(string) $f['name']] = true;
		}
		$nextVersion = $ct->getSchemaVersion() + 1;
		$nowIso = new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM);

		foreach ($operations as $op) {
			if (FieldMigrationOperation::TYPE_COERCE !== $op->type || FieldMigrationOperation::ON_FAILURE_KEEP !== $op->onFailure) {
				continue;
			}
			$curField = $currentByName[$op->field] ?? null;
			if (null === $curField) {
				continue;
			}
			$legacyName = FieldMigrationOperation::legacyFieldNameFor($op->field);
			if (isset($proposedNames[$legacyName])) {
				throw new \InvalidArgumentException(sprintf('Legacy shadow field "%s" must not be manually defined in the proposed schema.', $legacyName));
			}
			$proposedNames[$legacyName] = true;
			$proposed[] = [
				'name' => $legacyName,
				'label' => ((string) ($curField['label'] ?? $op->field)).' (Legacy)',
				'type' => (string) ($curField['type'] ?? 'text'),
				'required' => false,
				'localized' => (bool) ($curField['localized'] ?? false),
				'searchable' => false,
				'filterable' => false,
				'sortable' => false,
				'options' => is_array($curField['options'] ?? null) ? array_values($curField['options']) : [],
				'pattern' => null,
				'min' => null,
				'max' => null,
				'deprecated' => true,
				'deprecatedInVersion' => $nextVersion,
				'deprecatedAt' => $nowIso,
			];
		}

		return $proposed;
	}

	/**
	 * @param list<FieldMigrationOperation> $operations
	 */
	private function hasActiveBypassGracePeriod(array $operations): bool
	{
		foreach ($operations as $op) {
			if (FieldMigrationOperation::TYPE_DROP === $op->type && $op->bypassGracePeriod) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param array<string, mixed> $row
	 *
	 * @return array<string, mixed>
	 */
	private static function formatRunRow(array $row): array
	{
		return [
			'id' => (int) $row['id'],
			'contentTypeId' => (int) $row['content_type_id'],
			'siteId' => (int) $row['site_id'],
			'slug' => (string) $row['content_type_slug'],
			'fromVersion' => (int) $row['from_version'],
			'toVersion' => (int) $row['to_version'],
			'status' => (string) $row['status'],
			'actorId' => (int) $row['actor_id'],
			'actorType' => (string) $row['actor_type'],
			'batchJobId' => null !== $row['batch_job_id'] ? (int) $row['batch_job_id'] : null,
			'affectedEntries' => (int) $row['affected_entries'],
			'affectedValues' => (int) $row['affected_values'],
			'failedValues' => (int) $row['failed_values'],
			'errorMessage' => $row['error_message'],
			'followupState' => is_string($row['followup_state'] ?? null) ? (json_decode($row['followup_state'], true) ?? []) : [],
			'prunedAt' => $row['pruned_at'],
			'createdAt' => $row['created_at'],
			'completedAt' => $row['completed_at'],
		];
	}
}
