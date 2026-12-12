<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\SchemaEvolution;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Content\SchemaEvolution\Event\ContentTypeSchemaMigratedEvent;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\ContentTypeDefinition;
use iikiti\CMS\Entity\Object\CustomContentEntry;
use iikiti\CMS\Plugin\ObjectPropertyDefinitionRegistry;
use iikiti\CMS\Service\DatabaseCacheManager;
use iikiti\CMS\Service\LocalizedPropertyIndexUpdater;
use iikiti\CMS\Web\CustomContent\CustomContentEntryValidator;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Executes staged, non-destructive schema migrations for {@see ContentTypeDefinition}:
 * 1. Acquires durable run lock (`content_type_schema_migrations` row + exclusive advisory lock).
 * 2. Stages transformed values + backups in `content_type_schema_migration_values` (never touching `object_properties`).
 * 3. Finalizes in one exclusive-lock transaction (`UPDATE ... FROM`, `INSERT`, `DELETE`, schema + version bump).
 * 4. Runs explicit, idempotent post-commit followups (localized index refresh, cache generation bump, registry reset, EM clear).
 */
final readonly class SchemaMigrationExecutor
{
	public const DEFAULT_SYNC_VALUE_THRESHOLD = 500;
	public const STAGE_CHUNK_SIZE = 100;

	public function __construct(
		private Connection $connection,
		private EntityManagerInterface $entityManager,
		private DatabaseTableNameResolver $tableNames,
		private SchemaWriteLock $writeLock,
		private FieldValueCoercer $coercer,
		private CustomContentEntryValidator $validator,
		private ObjectPropertyDefinitionRegistry $propertyRegistry,
		private ?LocalizedPropertyIndexUpdater $localizedIndexUpdater = null,
		private ?DatabaseCacheManager $cacheManager = null,
		private ?AuditRecorder $auditRecorder = null,
		private ?EventDispatcherInterface $eventDispatcher = null,
		private int $syncValueThreshold = self::DEFAULT_SYNC_VALUE_THRESHOLD,
	) {
	}

	public function getSyncValueThreshold(): int
	{
		return $this->syncValueThreshold;
	}

	/**
	 * @param list<array<string, mixed>>    $proposedSchema
	 * @param list<FieldMigrationOperation> $operations
	 */
	public function startRun(
		ContentTypeDefinition $ct,
		array $proposedSchema,
		array $operations,
		int $actorId,
		string $actorType = 'user',
		?int $batchJobId = null,
	): int {
		$slug = $ct->getSlug();
		$ctId = (int) $ct->getId();
		$siteId = (int) $ct->getSiteId();
		$fromVersion = $ct->getSchemaVersion();
		$toVersion = $fromVersion + 1;

		$migrationsTable = $this->tableNames->resolve('content_type_schema_migrations');
		$opsArray = array_map(static fn (FieldMigrationOperation $op): array => $op->toArray(), $operations);

		try {
			/** @var int $runId */
			$runId = $this->connection->transactional(function () use (
				$slug,
				$migrationsTable,
				$ctId,
				$siteId,
				$fromVersion,
				$toVersion,
				$ct,
				$proposedSchema,
				$opsArray,
				$actorId,
				$actorType,
				$batchJobId,
			): int {
				$this->writeLock->acquireExclusiveXact($siteId, $slug);

				// Re-read current schema version uncached under exclusive lock to prevent TOCTOU race.
				$objectsTable = $this->resolveObjectsTable();
				$liveVersion = $this->connection->fetchOne(
					sprintf('SELECT ct_schema_version FROM %s WHERE id = :ctId', $objectsTable),
					['ctId' => $ctId],
				);
				if (is_numeric($liveVersion) && (int) $liveVersion !== $fromVersion) {
					throw new \DomainException(sprintf('schema_version_conflict: expected v%d, current is v%d.', $fromVersion, (int) $liveVersion));
				}

				$id = $this->connection->fetchOne(
					sprintf(
						'INSERT INTO %s (content_type_id, site_id, content_type_slug, from_version, to_version, old_schema, new_schema, operations, status, actor_id, actor_type, batch_job_id)
						 VALUES (:ctId, :siteId, :slug, :fromVer, :toVer, :oldSchema, :newSchema, :ops, \'running\', :actorId, :actorType, :batchJobId)
						 RETURNING id',
						$migrationsTable,
					),
					[
						'ctId' => $ctId,
						'siteId' => $siteId,
						'slug' => $slug,
						'fromVer' => $fromVersion,
						'toVer' => $toVersion,
						'oldSchema' => json_encode($ct->getFieldSchema(), JSON_THROW_ON_ERROR),
						'newSchema' => json_encode($proposedSchema, JSON_THROW_ON_ERROR),
						'ops' => json_encode($opsArray, JSON_THROW_ON_ERROR),
						'actorId' => $actorId,
						'actorType' => $actorType,
						'batchJobId' => $batchJobId,
					],
				);

				return (int) $id;
			});
		} catch (UniqueConstraintViolationException $e) {
			$activeId = $this->writeLock->findActiveRunIdForContentType($ctId) ?? 0;

			throw new ContentTypeSchemaLockedException($slug, $activeId, $e);
		}

		return $runId;
	}

	/**
	 * @param list<array<string, mixed>>    $proposedSchema
	 * @param list<FieldMigrationOperation> $operations
	 *
	 * @return array<string, mixed>
	 */
	public function executeSync(
		ContentTypeDefinition $ct,
		array $proposedSchema,
		array $operations,
		int $actorId,
		string $actorType = 'user',
	): array {
		$currentSchema = $ct->getFieldSchema();
		$runId = $this->startRun($ct, $proposedSchema, $operations, $actorId, $actorType);

		try {
			$allEntryIds = $this->fetchAllEntryIds($ct);
			$totalStaged = 0;
			$totalFailed = 0;

			foreach (array_chunk($allEntryIds, self::STAGE_CHUNK_SIZE) as $chunk) {
				$res = $this->stageChunk($runId, $ct, $currentSchema, $proposedSchema, $operations, $chunk);
				$totalStaged += $res['staged'];
				$totalFailed += $res['failed'];
			}

			return $this->finalizeRun($runId, $ct, $proposedSchema, $operations, count($allEntryIds), $actorId, $actorType, $totalFailed);
		} catch (\Throwable $e) {
			$this->failRun($runId, $e->getMessage(), $ct, $actorId, $actorType);

			throw $e;
		}
	}

	/**
	 * @return list<int>
	 */
	public function fetchAllEntryIds(ContentTypeDefinition $ct): array
	{
		$objectsTable = $this->resolveObjectsTable();
		$ctSiteId = (int) $ct->getSiteId();
		$siteClause = $ctSiteId > 0 ? ' AND site_id = :siteId' : '';
		$params = ['slug' => $ct->getSlug()];
		if ($ctSiteId > 0) {
			$params['siteId'] = $ctSiteId;
		}

		$rows = $this->connection->fetchFirstColumn(
			sprintf("SELECT id FROM %s WHERE type = 'customcontententry' AND cce_content_type_slug = :slug%s ORDER BY id ASC", $objectsTable, $siteClause),
			$params,
		);

		return array_map(static fn (mixed $v): int => (int) $v, $rows);
	}

	/**
	 * Stages transformed values for a chunk of entry IDs into
	 * `content_type_schema_migration_values` without modifying `object_properties`.
	 *
	 * @param list<array<string, mixed>>    $currentSchema
	 * @param list<array<string, mixed>>    $proposedSchema
	 * @param list<FieldMigrationOperation> $operations
	 * @param list<int>                     $entryIds
	 *
	 * @return array{staged: int, failed: int}
	 */
	public function stageChunk(
		int $runId,
		ContentTypeDefinition $ct,
		array $currentSchema,
		array $proposedSchema,
		array $operations,
		array $entryIds,
	): array {
		if ([] === $entryIds || [] === $operations) {
			return ['staged' => 0, 'failed' => 0];
		}

		$currentByName = [];
		foreach ($currentSchema as $f) {
			$currentByName[(string) $f['name']] = $f;
		}
		$proposedByName = [];
		foreach ($proposedSchema as $f) {
			$proposedByName[(string) $f['name']] = $f;
		}

		$objectsTable = $this->resolveObjectsTable();
		$propsTable = $this->tableNames->resolve('object_properties');
		$valuesTable = $this->tableNames->resolve('content_type_schema_migration_values');
		$migrationsTable = $this->tableNames->resolve('content_type_schema_migrations');

		// Verify run is still running and clear any prior staged rows for these entryIds (chunk-retry idempotency).
		$status = $this->connection->fetchOne(sprintf('SELECT status FROM %s WHERE id = :runId', $migrationsTable), ['runId' => $runId]);
		if ('running' !== $status) {
			return ['staged' => 0, 'failed' => 0];
		}

		$placeholders = implode(',', array_fill(0, count($entryIds), '?'));
		$this->connection->executeStatement(
			sprintf('DELETE FROM %s WHERE run_id = ? AND object_id IN (%s)', $valuesTable, $placeholders),
			array_merge([$runId], $entryIds),
		);

		$entrySiteRows = $this->connection->fetchAllAssociative(
			sprintf('SELECT id, site_id FROM %s WHERE id IN (%s)', $objectsTable, $placeholders),
			$entryIds,
		);
		$siteByEntry = [];
		foreach ($entrySiteRows as $r) {
			$siteByEntry[(int) $r['id']] = (int) $r['site_id'];
		}
		$localesBySite = $this->loadDefaultLocales(array_values(array_unique(array_values($siteByEntry))));

		// Collect all property names touched by operations (including orphan targets).
		$propNames = [];
		foreach ($operations as $op) {
			$propNames[$op->field] = true;
			if (null !== $op->to) {
				$propNames[$op->to] = true;
			}
		}
		$propNameList = array_keys($propNames);
		$namePlaceholders = implode(',', array_fill(0, count($propNameList), '?'));

		$existingRows = $this->connection->fetchAllAssociative(
			sprintf('SELECT object_id, name, value FROM %s WHERE object_id IN (%s) AND name IN (%s) ORDER BY id ASC', $propsTable, $placeholders, $namePlaceholders),
			array_merge($entryIds, $propNameList),
		);
		$propsByEntry = [];
		foreach ($existingRows as $r) {
			$oid = (int) $r['object_id'];
			$propsByEntry[$oid][(string) $r['name']] = is_string($r['value']) ? json_decode($r['value'], true) : $r['value'];
		}

		$staged = 0;
		$failed = 0;

		foreach ($entryIds as $oid) {
			$sid = $siteByEntry[$oid] ?? (int) $ct->getSiteId();
			$entryProps = $propsByEntry[$oid] ?? [];

			foreach ($operations as $op) {
				if (FieldMigrationOperation::TYPE_RENAME === $op->type && null !== $op->to) {
					if ($op->purgeOrphans && array_key_exists($op->to, $entryProps)) {
						$this->insertStagedRow($valuesTable, $runId, $oid, $sid, $op->to, null, $entryProps[$op->to], null, true, 'delete');
						++$staged;
					}
					if (array_key_exists($op->field, $entryProps)) {
						$this->insertStagedRow($valuesTable, $runId, $oid, $sid, $op->field, $op->to, $entryProps[$op->field], $entryProps[$op->field], true, 'rename');
						++$staged;
					}
				} elseif (FieldMigrationOperation::TYPE_DROP === $op->type) {
					if (array_key_exists($op->field, $entryProps)) {
						$this->insertStagedRow($valuesTable, $runId, $oid, $sid, $op->field, null, $entryProps[$op->field], null, true, 'delete');
						++$staged;
					}
				} elseif (FieldMigrationOperation::TYPE_COERCE === $op->type) {
					if (!array_key_exists($op->field, $entryProps)) {
						continue;
					}
					$oldVal = $entryProps[$op->field];
					$curField = $currentByName[$op->field] ?? null;
					$newField = $proposedByName[$op->field] ?? null;
					if (null === $curField || null === $newField) {
						continue;
					}

					$defaultLocale = $localesBySite[$sid] ?? 'en';
					$coerced = $this->coercer->coerce($curField, $newField, $oldVal, $defaultLocale, $op->valueMap);
					$newVal = null;
					$ok = $coerced['ok'];
					if ($ok) {
						try {
							$newVal = $this->validator->validateFieldValue($newField, $coerced['value'], $sid);
						} catch (\InvalidArgumentException) {
							$ok = false;
						}
					}

					if (!$ok) {
						++$failed;
						if (FieldMigrationOperation::ON_FAILURE_ABORT === $op->onFailure) {
							throw new \RuntimeException(sprintf('Coercion failed for field "%s" on entry #%d (onFailure=abort).', $op->field, $oid));
						}
						if (FieldMigrationOperation::ON_FAILURE_KEEP === $op->onFailure) {
							$legacyName = FieldMigrationOperation::legacyFieldNameFor($op->field);
							$this->insertStagedRow($valuesTable, $runId, $oid, $sid, $legacyName, null, null, $oldVal, false, 'insert');
							++$staged;
							$newVal = null !== $op->value ? $this->validator->validateFieldValue($newField, $op->value, $sid) : null;
						} elseif (FieldMigrationOperation::ON_FAILURE_NULL === $op->onFailure) {
							$newVal = null;
						} else {
							$newVal = $this->validator->validateFieldValue($newField, $op->value, $sid);
						}
					}

					$this->insertStagedRow($valuesTable, $runId, $oid, $sid, $op->field, null, $oldVal, $newVal, true, 'update');
					++$staged;
				} elseif (FieldMigrationOperation::TYPE_BACKFILL === $op->type) {
					$newField = $proposedByName[$op->field] ?? null;
					if (null === $newField) {
						continue;
					}
					$existed = array_key_exists($op->field, $entryProps);
					$oldVal = $entryProps[$op->field] ?? null;
					if ($op->purgeOrphans && $existed) {
						$this->insertStagedRow($valuesTable, $runId, $oid, $sid, $op->field, null, $oldVal, null, true, 'delete');
						++$staged;
						$existed = false;
						$oldVal = null;
					}
					$isEmpty = !$existed || null === $oldVal || '' === $oldVal || [] === $oldVal;

					$isInvalid = false;
					if (!$isEmpty && in_array($op->when, [FieldMigrationOperation::WHEN_INVALID, FieldMigrationOperation::WHEN_EMPTY_OR_INVALID], true)) {
						try {
							$this->validator->validateFieldValue($newField, $oldVal, $sid);
						} catch (\InvalidArgumentException) {
							$isInvalid = true;
						}
					}

					$shouldBackfill = match ($op->when) {
						FieldMigrationOperation::WHEN_EMPTY => $isEmpty,
						FieldMigrationOperation::WHEN_INVALID => $isInvalid,
						default => $isEmpty || $isInvalid,
					};

					if ($shouldBackfill) {
						$cleanDefault = $this->validator->validateFieldValue($newField, $op->value, $sid);
						$this->insertStagedRow(
							$valuesTable,
							$runId,
							$oid,
							$sid,
							$op->field,
							null,
							$existed ? $oldVal : null,
							$cleanDefault,
							$existed,
							$existed ? 'update' : 'insert',
						);
						++$staged;
					}
				}
			}
		}

		return ['staged' => $staged, 'failed' => $failed];
	}

	/**
	 * Applies all staged value rows in one exclusive-lock transaction, updates
	 * `field_schema` + `schemaVersion`, marks the run `completed`, and runs
	 * post-commit followups.
	 *
	 * @param list<array<string, mixed>>    $proposedSchema
	 * @param list<FieldMigrationOperation> $operations
	 *
	 * @return array<string, mixed>
	 */
	public function finalizeRun(
		int $runId,
		ContentTypeDefinition $ct,
		array $proposedSchema,
		array $operations,
		int $affectedEntries = 0,
		int $actorId = 0,
		string $actorType = 'user',
		int $failedValues = 0,
	): array {
		$slug = $ct->getSlug();
		$siteId = (int) $ct->getSiteId();
		$migrationsTable = $this->tableNames->resolve('content_type_schema_migrations');
		$valuesTable = $this->tableNames->resolve('content_type_schema_migration_values');
		$propsTable = $this->tableNames->resolve('object_properties');
		$nextVersion = $ct->getSchemaVersion() + 1;
		$localizedChanged = $this->hasLocalizedOrIndexedChange($ct->getFieldSchema(), $proposedSchema);
		$affectedValues = 0;

		$this->writeLock->runAsExecutor(function () use (
			$slug,
			$siteId,
			$runId,
			$migrationsTable,
			$valuesTable,
			$propsTable,
			$ct,
			$proposedSchema,
			$nextVersion,
			$affectedEntries,
			&$affectedValues,
			$failedValues,
		): void {
			$this->connection->transactional(function () use (
				$slug,
				$siteId,
				$runId,
				$migrationsTable,
				$valuesTable,
				$propsTable,
				$ct,
				$proposedSchema,
				$nextVersion,
				$affectedEntries,
				&$affectedValues,
				$failedValues,
			): void {
				$this->writeLock->acquireExclusiveXact($siteId, $slug);

				$updated = $this->connection->executeStatement(
					sprintf("UPDATE %s SET status = 'finalizing' WHERE id = :runId AND content_type_id = :ctId AND status = 'running'", $migrationsTable),
					['runId' => $runId, 'ctId' => (int) $ct->getId()],
				);
				if (1 !== $updated) {
					throw new \DomainException(sprintf('Schema migration run #%d is no longer running and cannot be finalized.', $runId));
				}

				$affectedValues = (int) $this->connection->fetchOne(
					sprintf('SELECT COUNT(*) FROM %s WHERE run_id = :runId', $valuesTable),
					['runId' => $runId],
				);

				// 1. Delete dropped and purged-orphan rows first (prevents rename collision).
				$this->connection->executeStatement(
					sprintf(
						"DELETE FROM %s op
						 USING %s v
						 WHERE v.run_id = :runId AND v.action = 'delete'
						   AND op.object_id = v.object_id AND op.name = v.property_name",
						$propsTable,
						$valuesTable,
					),
					['runId' => $runId],
				);

				// 2. Apply updates (preserving object_properties row IDs; COALESCE guarantees NOT NULL JSON).
				$this->connection->executeStatement(
					sprintf(
						"UPDATE %s op
						 SET value = COALESCE(v.new_value::json, 'null'::json), created = NOW()
						 FROM %s v
						 WHERE v.run_id = :runId AND v.action = 'update'
						   AND op.object_id = v.object_id AND op.name = v.property_name",
						$propsTable,
						$valuesTable,
					),
					['runId' => $runId],
				);

				// 3. Apply renames (preserving object_properties row IDs).
				$this->connection->executeStatement(
					sprintf(
						"UPDATE %s op
						 SET name = v.new_property_name, created = NOW()
						 FROM %s v
						 WHERE v.run_id = :runId AND v.action = 'rename'
						   AND op.object_id = v.object_id AND op.name = v.property_name",
						$propsTable,
						$valuesTable,
					),
					['runId' => $runId],
				);

				// 4. Insert newly backfilled rows (`existed_before = false`).
				$this->connection->executeStatement(
					sprintf(
						"INSERT INTO %s (object_id, name, value, secret, created)
						 SELECT v.object_id, v.property_name, COALESCE(v.new_value::json, 'null'::json), FALSE, NOW()
						 FROM %s v
						 WHERE v.run_id = :runId AND v.action = 'insert'",
						$propsTable,
						$valuesTable,
					),
					['runId' => $runId],
				);

				// 5. Update ContentTypeDefinition schema and bump schemaVersion.
				$ct->setFieldSchema($proposedSchema);
				$ct->setSchemaVersion($nextVersion);
				$this->entityManager->flush();

				// 6. Mark run completed.
				$this->connection->executeStatement(
					sprintf(
						"UPDATE %s
						 SET status = 'completed', affected_entries = :entries, affected_values = :vals, failed_values = :failed, completed_at = NOW()
						 WHERE id = :runId",
						$migrationsTable,
					),
					[
						'entries' => $affectedEntries,
						'vals' => $affectedValues,
						'failed' => $failedValues,
						'runId' => $runId,
					],
				);
			});
		});

		// Post-commit followups (explicit, idempotent).
		$followups = $this->runPostCommitFollowups($runId, $ct, $localizedChanged);
		$this->recordAudit($ct, 'schema_migrated', sprintf('Migrated schema for "%s" (v%d → v%d).', $slug, $nextVersion - 1, $nextVersion), $actorId, $actorType, [
			'runId' => $runId,
			'affectedEntries' => $affectedEntries,
			'affectedValues' => $affectedValues,
		]);
		$this->eventDispatcher?->dispatch(new ContentTypeSchemaMigratedEvent(
			contentTypeId: (int) $ct->getId(),
			siteId: $siteId,
			slug: $slug,
			logicalType: $ct->getLogicalObjectType(),
			fromVersion: $nextVersion - 1,
			toVersion: $nextVersion,
			runId: $runId,
			eventAction: 'migrated',
			changeKinds: array_values(array_unique(array_map(static fn (FieldMigrationOperation $op): string => $op->type, $operations))),
			affectedEntries: $affectedEntries,
		));

		return [
			'runId' => $runId,
			'status' => $followups['allOk'] ? 'completed' : 'completed_with_followups',
			'schemaVersion' => $nextVersion,
			'affectedEntries' => $affectedEntries,
			'affectedValues' => $affectedValues,
			'failedValues' => $failedValues,
			'followups' => $followups['steps'],
		];
	}

	/**
	 * @return array{allOk: bool, steps: array<string, string>}
	 */
	public function runPostCommitFollowups(int $runId, ContentTypeDefinition $ct, bool $localizedChanged = false): array
	{
		$steps = [];
		$allOk = true;

		try {
			$this->propertyRegistry->reset();
			$steps['propertyRegistryReset'] = 'ok';
		} catch (\Throwable $e) {
			$steps['propertyRegistryReset'] = 'error: '.$e->getMessage();
			$allOk = false;
		}

		if ($localizedChanged && null !== $this->localizedIndexUpdater) {
			try {
				$siteId = (int) $ct->getSiteId();
				if ($siteId > 0) {
					$this->localizedIndexUpdater->rebuildSite($siteId);
				} else {
					$this->localizedIndexUpdater->rebuildAll();
				}
				$steps['localizedIndex'] = 'ok';
			} catch (\Throwable $e) {
				$steps['localizedIndex'] = 'error: '.$e->getMessage();
				$allOk = false;
			}
		}

		if (null !== $this->cacheManager) {
			try {
				$this->cacheManager->bumpGeneration(CustomContentEntry::class);
				$this->cacheManager->bumpGeneration(ContentTypeDefinition::class);
				$steps['cacheGeneration'] = 'ok';
			} catch (\Throwable $e) {
				$steps['cacheGeneration'] = 'error: '.$e->getMessage();
				$allOk = false;
			}
		}

		$this->entityManager->clear();
		$steps['entityManagerClear'] = 'ok';

		$migrationsTable = $this->tableNames->resolve('content_type_schema_migrations');
		$this->connection->executeStatement(
			sprintf('UPDATE %s SET status = :status, followup_state = :state WHERE id = :runId', $migrationsTable),
			[
				'status' => $allOk ? 'completed' : 'completed_with_followups',
				'state' => json_encode($steps, JSON_THROW_ON_ERROR),
				'runId' => $runId,
			],
		);

		return ['allOk' => $allOk, 'steps' => $steps];
	}

	public function failRun(
		int $runId,
		string $errorMessage,
		?ContentTypeDefinition $ct = null,
		int $actorId = 0,
		string $actorType = 'user',
	): void {
		$migrationsTable = $this->tableNames->resolve('content_type_schema_migrations');
		$valuesTable = $this->tableNames->resolve('content_type_schema_migration_values');
		$safeMessage = str_contains($errorMessage, 'SQLSTATE[') ? 'Database error during schema migration.' : mb_substr($errorMessage, 0, 500);

		$this->connection->transactional(function () use ($migrationsTable, $valuesTable, $runId, $safeMessage): void {
			$updated = $this->connection->executeStatement(
				sprintf("UPDATE %s SET status = 'failed', error_message = :err, completed_at = NOW() WHERE id = :runId AND status IN ('running', 'finalizing')", $migrationsTable),
				['err' => $safeMessage, 'runId' => $runId],
			);
			if (1 === $updated) {
				$this->connection->executeStatement(
					sprintf('DELETE FROM %s WHERE run_id = :runId', $valuesTable),
					['runId' => $runId],
				);
			}
		});

		if ($ct instanceof ContentTypeDefinition) {
			$this->recordAudit($ct, 'schema_migration_failed', sprintf('Schema migration #%d failed for "%s".', $runId, $ct->getSlug()), $actorId, $actorType, [
				'runId' => $runId,
			]);
		}
	}

	public function cancelRun(int $runId, ContentTypeDefinition $ct, int $actorId, string $actorType = 'user'): void
	{
		$migrationsTable = $this->tableNames->resolve('content_type_schema_migrations');
		$valuesTable = $this->tableNames->resolve('content_type_schema_migration_values');

		$this->connection->transactional(function () use ($migrationsTable, $valuesTable, $runId, $ct): void {
			$this->writeLock->acquireExclusiveXact((int) $ct->getSiteId(), $ct->getSlug());

			$updated = $this->connection->executeStatement(
				sprintf("UPDATE %s SET status = 'cancelled', completed_at = NOW() WHERE id = :runId AND content_type_id = :ctId AND status IN ('running', 'finalizing')", $migrationsTable),
				['runId' => $runId, 'ctId' => (int) $ct->getId()],
			);
			if (1 !== $updated) {
				throw new \DomainException(sprintf('Schema migration run #%d is not active and cannot be cancelled.', $runId));
			}

			$this->connection->executeStatement(
				sprintf('DELETE FROM %s WHERE run_id = :runId', $valuesTable),
				['runId' => $runId],
			);
		});

		$this->recordAudit($ct, 'schema_migration_cancelled', sprintf('Cancelled schema migration #%d for "%s".', $runId, $ct->getSlug()), $actorId, $actorType, ['runId' => $runId]);
	}

	public function countModifiedSinceRun(int $runId, ContentTypeDefinition $ct): int
	{
		$migrationsTable = $this->tableNames->resolve('content_type_schema_migrations');
		$propsTable = $this->tableNames->resolve('object_properties');
		$objectsTable = $this->resolveObjectsTable();

		$row = $this->connection->fetchAssociative(
			sprintf('SELECT completed_at, operations FROM %s WHERE id = :runId AND content_type_id = :ctId', $migrationsTable),
			['runId' => $runId, 'ctId' => (int) $ct->getId()],
		);
		if (false === $row || !is_string($row['completed_at']) || '' === $row['completed_at']) {
			return 0;
		}

		$ctSiteId = (int) $ct->getSiteId();
		$siteClause = $ctSiteId > 0 ? ' AND o.site_id = :siteId' : '';
		$params = ['slug' => $ct->getSlug(), 'since' => $row['completed_at']];
		if ($ctSiteId > 0) {
			$params['siteId'] = $ctSiteId;
		}

		return (int) $this->connection->fetchOne(
			sprintf(
				"SELECT COUNT(DISTINCT op.object_id)
				 FROM %s op
				 INNER JOIN %s o ON o.id = op.object_id
				 WHERE o.type = 'customcontententry' AND o.cce_content_type_slug = :slug%s
				   AND op.created > :since",
				$propsTable,
				$objectsTable,
				$siteClause,
			),
			$params,
		);
	}

	/**
	 * Restores a previously completed migration run by reversing all recorded
	 * updates, whole-type renames, drops/purges, and backfill inserts in a new
	 * migration run.
	 *
	 * @return array<string, mixed>
	 */
	public function restoreRun(int $runId, ContentTypeDefinition $ct, int $actorId, string $actorType = 'user'): array
	{
		$migrationsTable = $this->tableNames->resolve('content_type_schema_migrations');
		$valuesTable = $this->tableNames->resolve('content_type_schema_migration_values');
		$propsTable = $this->tableNames->resolve('object_properties');
		$objectsTable = $this->resolveObjectsTable();

		$run = $this->connection->fetchAssociative(
			sprintf('SELECT * FROM %s WHERE id = :runId AND content_type_id = :ctId', $migrationsTable),
			['runId' => $runId, 'ctId' => (int) $ct->getId()],
		);
		if (false === $run) {
			throw new \InvalidArgumentException(sprintf('Schema migration run #%d not found.', $runId));
		}
		if (!in_array($run['status'], ['completed', 'completed_with_followups'], true)) {
			throw new \InvalidArgumentException(sprintf('Schema migration run #%d cannot be restored from status "%s".', $runId, (string) $run['status']));
		}
		if (null !== $run['pruned_at']) {
			throw new \InvalidArgumentException(sprintf('Schema migration run #%d backup values have been pruned and cannot be restored.', $runId));
		}
		if ($ct->getSchemaVersion() !== (int) $run['to_version']) {
			throw new \InvalidArgumentException(sprintf('Cannot restore run #%d: current schemaVersion (%d) does not match run to_version (%d).', $runId, $ct->getSchemaVersion(), (int) $run['to_version']));
		}

		/** @var list<array<string, mixed>> $oldSchema */
		$oldSchema = json_decode((string) $run['old_schema'], true) ?? [];
		/** @var list<array<string, mixed>> $opsRaw */
		$opsRaw = json_decode((string) $run['operations'], true) ?? [];

		$restoreRunId = $this->startRun($ct, $oldSchema, [], $actorId, $actorType);
		$slug = $ct->getSlug();
		$nextVersion = $ct->getSchemaVersion() + 1;
		$ctSiteId = (int) $ct->getSiteId();
		$siteClause = $ctSiteId > 0 ? ' AND o.site_id = :siteId' : '';
		$localizedChanged = $this->hasLocalizedOrIndexedChange($ct->getFieldSchema(), $oldSchema);

		try {
			$this->writeLock->runAsExecutor(function () use (
				$slug,
				$runId,
				$restoreRunId,
				$migrationsTable,
				$valuesTable,
				$propsTable,
				$objectsTable,
				$opsRaw,
				$ct,
				$oldSchema,
				$nextVersion,
				$ctSiteId,
				$siteClause,
			): void {
				$this->connection->transactional(function () use (
					$slug,
					$runId,
					$restoreRunId,
					$migrationsTable,
					$valuesTable,
					$propsTable,
					$objectsTable,
					$opsRaw,
					$ct,
					$oldSchema,
					$nextVersion,
					$ctSiteId,
					$siteClause,
				): void {
					$this->writeLock->acquireExclusiveXact($ctSiteId, $slug);

					// 1. Delete rows inserted by backfill (`existed_before = false`).
					$this->connection->executeStatement(
						sprintf(
							"DELETE FROM %s op
							 USING %s v
							 WHERE v.run_id = :origRunId AND v.action = 'insert' AND v.existed_before = FALSE
							   AND op.object_id = v.object_id AND op.name = v.property_name",
							$propsTable,
							$valuesTable,
						),
						['origRunId' => $runId],
					);

					// 2. Restore updated rows to `old_value`.
					$this->connection->executeStatement(
						sprintf(
							"UPDATE %s op
							 SET value = COALESCE(v.old_value::json, 'null'::json), created = NOW()
							 FROM %s v
							 WHERE v.run_id = :origRunId AND v.action = 'update'
							   AND op.object_id = v.object_id AND op.name = v.property_name",
							$propsTable,
							$valuesTable,
						),
						['origRunId' => $runId],
					);

					// 3. Reverse renames across the WHOLE type (covers post-run edits under the new name).
					foreach ($opsRaw as $opData) {
						if (($opData['type'] ?? '') === FieldMigrationOperation::TYPE_RENAME && is_string($opData['from'] ?? null) && is_string($opData['to'] ?? null)) {
							$params = [
								'oldName' => $opData['from'],
								'newName' => $opData['to'],
								'slug' => $slug,
							];
							if ($ctSiteId > 0) {
								$params['siteId'] = $ctSiteId;
							}
							$this->connection->executeStatement(
								sprintf(
									"UPDATE %s op
									 SET name = :oldName, created = NOW()
									 FROM %s o
									 WHERE op.object_id = o.id
									   AND o.type = 'customcontententry' AND o.cce_content_type_slug = :slug%s
									   AND op.name = :newName",
									$propsTable,
									$objectsTable,
									$siteClause,
								),
								$params,
							);
						}
					}

					// 4. Re-insert dropped / purged rows.
					$this->connection->executeStatement(
						sprintf(
							"INSERT INTO %s (object_id, name, value, secret, created)
							 SELECT v.object_id, v.property_name, COALESCE(v.old_value::json, 'null'::json), FALSE, NOW()
							 FROM %s v
							 WHERE v.run_id = :origRunId AND v.action = 'delete'",
							$propsTable,
							$valuesTable,
						),
						['origRunId' => $runId],
					);

					// 5. Restore old schema snapshot and bump schemaVersion forward.
					$ct->setFieldSchema($oldSchema);
					$ct->setSchemaVersion($nextVersion);
					$this->entityManager->flush();

					$this->connection->executeStatement(
						sprintf("UPDATE %s SET status = 'completed', completed_at = NOW() WHERE id = :restoreRunId", $migrationsTable),
						['restoreRunId' => $restoreRunId],
					);
				});
			});
		} catch (\Throwable $e) {
			$this->failRun($restoreRunId, $e->getMessage(), $ct, $actorId, $actorType);

			throw $e;
		}

		$followups = $this->runPostCommitFollowups($restoreRunId, $ct, $localizedChanged);
		$this->recordAudit($ct, 'schema_restored', sprintf('Restored schema for "%s" from run #%d (new v%d).', $slug, $runId, $nextVersion), $actorId, $actorType, [
			'restoredFromRunId' => $runId,
			'restoreRunId' => $restoreRunId,
		]);
		$this->eventDispatcher?->dispatch(new ContentTypeSchemaMigratedEvent(
			contentTypeId: (int) $ct->getId(),
			siteId: $ctSiteId,
			slug: $slug,
			logicalType: $ct->getLogicalObjectType(),
			fromVersion: $nextVersion - 1,
			toVersion: $nextVersion,
			runId: $restoreRunId,
			eventAction: 'restored',
			changeKinds: ['restore'],
			affectedEntries: (int) ($run['affected_entries'] ?? 0),
		));

		return [
			'restoreRunId' => $restoreRunId,
			'restoredFromRunId' => $runId,
			'schemaVersion' => $nextVersion,
			'followups' => $followups['steps'],
		];
	}

	/**
	 * @return array{allOk: bool, steps: array<string, string>}
	 */
	public function repairRun(int $runId, ContentTypeDefinition $ct): array
	{
		$migrationsTable = $this->tableNames->resolve('content_type_schema_migrations');
		$run = $this->connection->fetchAssociative(
			sprintf('SELECT old_schema, new_schema FROM %s WHERE id = :runId AND content_type_id = :ctId', $migrationsTable),
			['runId' => $runId, 'ctId' => (int) $ct->getId()],
		);
		if (false === $run) {
			throw new \InvalidArgumentException(sprintf('Schema migration run #%d not found.', $runId));
		}
		/** @var list<array<string, mixed>> $oldSchema */
		$oldSchema = json_decode((string) $run['old_schema'], true) ?? [];
		/** @var list<array<string, mixed>> $newSchema */
		$newSchema = json_decode((string) $run['new_schema'], true) ?? [];

		return $this->runPostCommitFollowups($runId, $ct, $this->hasLocalizedOrIndexedChange($oldSchema, $newSchema));
	}

	public function unlock(ContentTypeDefinition $ct, int $actorId, string $actorType = 'user'): ?int
	{
		$migrationsTable = $this->tableNames->resolve('content_type_schema_migrations');
		$valuesTable = $this->tableNames->resolve('content_type_schema_migration_values');
		$ctId = (int) $ct->getId();
		$unlockedId = null;

		$this->connection->transactional(function () use ($migrationsTable, $valuesTable, $ct, $ctId, &$unlockedId): void {
			$this->writeLock->acquireExclusiveXact((int) $ct->getSiteId(), $ct->getSlug());

			$activeId = $this->writeLock->findActiveRunIdForContentType($ctId);
			if (null === $activeId) {
				return;
			}

			$updated = $this->connection->executeStatement(
				sprintf("UPDATE %s SET status = 'failed', error_message = 'Unlocked manually.', completed_at = NOW() WHERE id = :runId AND content_type_id = :ctId AND status IN ('running', 'finalizing')", $migrationsTable),
				['runId' => $activeId, 'ctId' => $ctId],
			);
			if (1 === $updated) {
				$this->connection->executeStatement(
					sprintf('DELETE FROM %s WHERE run_id = :runId', $valuesTable),
					['runId' => $activeId],
				);
				$unlockedId = $activeId;
			}
		});

		if (null !== $unlockedId) {
			$this->recordAudit($ct, 'schema_unlocked', sprintf('Manually unlocked schema migration #%d for "%s".', $unlockedId, $ct->getSlug()), $actorId, $actorType, [
				'unlockedRunId' => $unlockedId,
			]);
		}

		return $unlockedId;
	}

	private function insertStagedRow(
		string $valuesTable,
		int $runId,
		int $objectId,
		int $siteId,
		string $propertyName,
		?string $newPropertyName,
		mixed $oldValue,
		mixed $newValue,
		bool $existedBefore,
		string $action,
	): void {
		$this->connection->executeStatement(
			sprintf(
				'INSERT INTO %s (run_id, object_id, site_id, property_name, new_property_name, old_value, new_value, existed_before, action)
				 VALUES (:runId, :objId, :siteId, :propName, :newPropName, :oldVal, :newVal, :existed, :action)',
				$valuesTable,
			),
			[
				'runId' => $runId,
				'objId' => $objectId,
				'siteId' => $siteId,
				'propName' => $propertyName,
				'newPropName' => $newPropertyName,
				'oldVal' => $existedBefore ? json_encode($oldValue, JSON_THROW_ON_ERROR) : null,
				'newVal' => 'delete' !== $action ? json_encode($newValue, JSON_THROW_ON_ERROR) : null,
				'existed' => $existedBefore ? 'true' : 'false',
				'action' => $action,
			],
		);
	}

	/**
	 * @param array<string, mixed> $details
	 */
	private function recordAudit(
		ContentTypeDefinition $ct,
		string $action,
		string $summary,
		int $actorId,
		string $actorType,
		array $details = [],
	): void {
		if (null === $this->auditRecorder) {
			return;
		}
		$this->auditRecorder->record(
			summary: $summary,
			action: $action,
			objectType: 'ContentTypeDefinition',
			objectId: (int) $ct->getId(),
			details: $details,
			siteId: (int) $ct->getSiteId(),
			actorType: $actorType,
		);
	}

	/**
	 * @param list<array<string, mixed>> $currentSchema
	 * @param list<array<string, mixed>> $proposedSchema
	 */
	private function hasLocalizedOrIndexedChange(array $currentSchema, array $proposedSchema): bool
	{
		$extract = static function (array $schema): array {
			$out = [];
			foreach ($schema as $f) {
				$name = (string) ($f['name'] ?? '');
				if ((bool) ($f['localized'] ?? false) || (bool) ($f['searchable'] ?? false) || (bool) ($f['sortable'] ?? false)) {
					$out[$name] = [
						'localized' => (bool) ($f['localized'] ?? false),
						'searchable' => (bool) ($f['searchable'] ?? false),
						'sortable' => (bool) ($f['sortable'] ?? false),
						'type' => (string) ($f['type'] ?? 'text'),
					];
				}
			}

			return $out;
		};

		return $extract($currentSchema) !== $extract($proposedSchema);
	}

	/**
	 * @param list<int> $siteIds
	 *
	 * @return array<int, string>
	 */
	private function loadDefaultLocales(array $siteIds): array
	{
		$positive = array_values(array_filter($siteIds, static fn (int $id): bool => $id > 0));
		if ([] === $positive) {
			return [];
		}
		try {
			$propsTable = $this->tableNames->resolve('object_properties');
			$placeholders = implode(',', array_fill(0, count($positive), '?'));
			$rows = $this->connection->fetchAllAssociative(
				sprintf("SELECT object_id, value FROM %s WHERE object_id IN (%s) AND name = 'default_locale'", $propsTable, $placeholders),
				$positive,
			);
			$out = [];
			foreach ($rows as $r) {
				$decoded = is_string($r['value']) ? json_decode($r['value'], true) : $r['value'];
				if (is_string($decoded) && '' !== trim($decoded)) {
					$out[(int) $r['object_id']] = trim($decoded);
				}
			}

			return $out;
		} catch (\Throwable) {
			return [];
		}
	}

	private function resolveObjectsTable(): string
	{
		try {
			$table = $this->tableNames->resolve('objects');
			$this->connection->fetchOne(sprintf('SELECT 1 FROM %s LIMIT 0', $table));

			return $table;
		} catch (\Throwable) {
			return $this->tableNames->resolve('object_lookup');
		}
	}
}
