<?php

declare(strict_types=1);

namespace iikiti\CMS\Transfer;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Batch\BatchMessageContext;
use iikiti\CMS\Batch\BatchMessageSkipped;
use iikiti\CMS\Content\Revision\RevisionKind;
use iikiti\CMS\Content\Revision\RevisionRecorder;
use iikiti\CMS\Content\Revision\RevisionState;
use iikiti\CMS\Content\Revision\Target\RevisionTargetRegistry;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Doctrine\SitePartitionManager;
use iikiti\CMS\Entity\AbstractDigitalAsset;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\ContentTypeDefinition;
use iikiti\CMS\Entity\Object\CustomContentEntry;
use iikiti\CMS\Entity\Object\ExternalDigitalAsset;
use iikiti\CMS\Entity\Object\NavigationMenu;
use iikiti\CMS\Entity\Object\Page;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\Taxonomy;
use iikiti\CMS\Entity\Object\TaxonomyTerm;
use iikiti\CMS\Entity\Object\Template;
use iikiti\CMS\Entity\Object\UploadedDigitalAsset;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Event\SiteTransferTableRowImportedEvent;
use iikiti\CMS\Query\Identifier\Table;
use iikiti\CMS\Query\PostgreSQLQueryBuilder;
use iikiti\CMS\Query\QueryBuilderFactory;
use iikiti\CMS\Query\Table\TableExportPolicy;
use iikiti\CMS\Query\Table\TableRegistry;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\CMS\Storage\AssetMimeTypeRegistry;
use iikiti\CMS\Storage\AssetStorageInterface;
use iikiti\CMS\Storage\CoreAssetMimeTypeProvider;
use iikiti\CMS\Transfer\Identity\IdentityMode;
use iikiti\CMS\Url\UriHelper;
use iikiti\CMS\Web\Taxonomy\TaxonomyService;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final class SiteTransferImporter
{
	private readonly AssetMimeTypeRegistry $mimeRegistry;

	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly Connection $connection,
		private readonly SiteTransferCatalog $catalog,
		private readonly SiteTransferCredentialVault $credentials,
		private readonly RemoteSiteClient $remote,
		private readonly AssetStorageInterface $storage,
		private readonly SiteRepository $sites,
		private readonly DatabaseTableNameResolver $tableNames,
		?AssetMimeTypeRegistry $mimeRegistry = null,
		private readonly ?RevisionRecorder $revisionRecorder = null,
		private readonly ?SitePartitionManager $sitePartitions = null,
		private readonly ?RevisionTargetRegistry $revisionTargets = null,
		private readonly ?TaxonomyService $taxonomyService = null,
		private readonly ?TableRegistry $tableRegistry = null,
		private readonly ?QueryBuilderFactory $queryBuilderFactory = null,
		private readonly ?EventDispatcherInterface $eventDispatcher = null,
	) {
		$this->mimeRegistry = $mimeRegistry ?? new AssetMimeTypeRegistry([new CoreAssetMimeTypeProvider()]);
	}

	/** @param array<string,mixed> $payload */
	public function importRecord(array $payload, BatchMessageContext $context): void
	{
		$creatorId = $this->connection->fetchOne($this->sql('SELECT created_by_user_id FROM batch_jobs WHERE id = :id'), ['id' => $context->batchId]);
		if (!is_scalar($creatorId) || '' === (string) $creatorId) {
			throw new \InvalidArgumentException('The importing administrator no longer exists.');
		}
		$this->processRecord(
			$payload,
			(string) $creatorId,
			static fn (string $message, array $details) => $context->report($message, $details),
			is_int($context->batchId) ? $context->batchId : (int) $context->batchId,
		);
	}

	/**
	 * Synchronously imports a single local blueprint record without requiring a BatchJob.
	 * Rejects remote-downloaded assets (UploadedDigitalAsset) and GLOBAL tables (fail closed).
	 *
	 * @param array<string,mixed>                                $payload
	 * @param (callable(string, array<string,mixed>): void)|null $onWarning
	 */
	public function importRecordDirect(array $payload, int|string $creatorId, ?callable $onWarning = null, IdentityMode $identityMode = IdentityMode::FRESH): void
	{
		$record = $payload['record'] ?? null;
		$type = is_array($record) ? ($record['type'] ?? null) : null;
		if (!is_array($record) || !is_string($type) || !$this->catalog->isSupportedType($type)) {
			throw new \InvalidArgumentException('Import record type is unsupported.');
		}
		if (is_a($type, UploadedDigitalAsset::class, true)) {
			throw new \InvalidArgumentException('Direct blueprint import does not support uploaded digital assets requiring remote downloads.');
		}
		if ($this->catalog->isGlobalTableType($type)) {
			throw new \InvalidArgumentException(sprintf('Direct blueprint import does not support global table "%s".', $type));
		}
		$creatorIdStr = trim((string) $creatorId);
		if (!ctype_digit($creatorIdStr) || (int) $creatorIdStr <= 0) {
			throw new \InvalidArgumentException('The importing administrator ID must be a positive integer.');
		}
		if (Site::class === $type) {
			$sourceSiteId = $payload['sourceSiteId'] ?? null;
			$sourceId = (string) ($record['sourceId'] ?? '');
			if (!is_scalar($sourceSiteId) || '' === $sourceId || $sourceId !== (string) $sourceSiteId) {
				throw new \InvalidArgumentException('Direct blueprint import rejects Site records whose sourceId does not match sourceSiteId.');
			}
		}
		$reporter = $onWarning ?? static function (string $message, array $details): void {};
		$this->processRecord($payload, $creatorIdStr, $reporter, null, $identityMode);
	}

	/**
	 * @param array<string,mixed>                         $payload
	 * @param callable(string, array<string,mixed>): void $reportWarning
	 */
	private function processRecord(array $payload, string $creatorId, callable $reportWarning, ?int $batchId, ?IdentityMode $identityMode = null): void
	{
		$effectiveIdentityMode = $identityMode ?? $this->resolveIdentityMode($payload);
		$record = $payload['record'] ?? null;
		$type = is_array($record) ? ($record['type'] ?? null) : null;
		if (!is_array($record) || !is_string($type) || !$this->catalog->isSupportedType($type)) {
			throw new \InvalidArgumentException('Import record type is unsupported.');
		}
		if (Site::class === $type && is_array($record['properties'] ?? null)) {
			unset($record['properties']['name'], $record['properties'][Site::DOMAIN_PROPERTY_KEY]);
		}
		$targetSiteId = $payload['destinationSiteId'] ?? null;
		$sourceSiteId = $payload['sourceSiteId'] ?? null;
		$sourceInstanceId = $payload['sourceInstanceId'] ?? null;
		if (!is_string($sourceInstanceId) || !is_scalar($sourceSiteId) || !is_scalar($targetSiteId)) {
			throw new \InvalidArgumentException('Import record identity is incomplete.');
		}
		if (str_starts_with($type, 'table:')) {
			$this->importTableRow($record, substr($type, 6), $sourceInstanceId, (string) $sourceSiteId, (string) $targetSiteId, $creatorId, $reportWarning);

			return;
		}
		$unresolved = [];
		$record['fields'] = $this->remapKnownReferences(is_array($record['fields'] ?? null) ? $record['fields'] : [], $sourceInstanceId, (string) $sourceSiteId, (string) $targetSiteId, $unresolved);
		$record['properties'] = $this->remapKnownReferences(is_array($record['properties'] ?? null) ? $record['properties'] : [], $sourceInstanceId, (string) $sourceSiteId, (string) $targetSiteId, $unresolved);
		$rawTermIds = $record['taxonomyTermIds'] ?? null;
		if (is_array($rawTermIds)) {
			$remappedTerms = [];
			foreach ($rawTermIds as $sourceTermId) {
				if (!is_int($sourceTermId) && !(is_string($sourceTermId) && ctype_digit($sourceTermId))) {
					continue;
				}
				$mappedTermId = $this->connection->fetchOne(
					$this->sql(' SELECT destination_object_id FROM site_transfer_object_map WHERE source_instance_id = :instance AND source_site_id = :sourceSite AND source_object_id = :sourceId AND destination_site_id = :destinationSite LIMIT 1'),
					['instance' => $sourceInstanceId, 'sourceSite' => (string) $sourceSiteId, 'sourceId' => (string) $sourceTermId, 'destinationSite' => (string) $targetSiteId],
				);
				if (false === $mappedTermId) {
					$unresolved[] = ['property' => 'taxonomyTermIds', 'sourceId' => (string) $sourceTermId];
					continue;
				}
				$remappedTerms[] = (int) $mappedTermId;
			}
			$record['taxonomyTermIds'] = $remappedTerms;
		}
		foreach ($unresolved as $reference) {
			$reportWarning('A selected object references a source object that was not imported or mapped.', $reference);
		}
		if (is_subclass_of($type, AbstractDigitalAsset::class)) {
			if (null === $batchId && is_a($type, UploadedDigitalAsset::class, true)) {
				throw new \InvalidArgumentException('Uploaded digital assets require a batch job for credentialed download.');
			}
			$this->importAsset($record, $payload, $batchId, $sourceInstanceId, (string) $sourceSiteId, (string) $targetSiteId, $creatorId, $effectiveIdentityMode);

			return;
		}
		$this->importObject($record, $sourceInstanceId, (string) $sourceSiteId, (string) $targetSiteId, $creatorId, $effectiveIdentityMode);
	}

	/**
	 * @param array<string,mixed>                         $record
	 * @param callable(string, array<string,mixed>): void $reportWarning
	 */
	private function importTableRow(
		array $record,
		string $tableName,
		string $sourceInstanceId,
		string $sourceSiteId,
		string $destinationSiteId,
		string $creatorId,
		callable $reportWarning,
	): void {
		$table = $this->tableRegistry?->find($tableName);
		if (null === $table || TableExportPolicy::EXCLUDED === $table->exportPolicy) {
			throw new \InvalidArgumentException(sprintf('Registered table "%s" is not exportable/importable.', $tableName));
		}
		if (TableExportPolicy::GLOBAL === $table->exportPolicy) {
			$creator = '' !== $creatorId ? $this->entityManager->find(User::class, $creatorId) : null;
			$roles = $creator instanceof User ? $creator->getRoles() : [];
			if (!in_array('ROLE_SUPER_ADMIN', $roles, true) && !in_array('ROLE_SYSTEM', $roles, true)) {
				throw new \InvalidArgumentException(sprintf('Importing global table "%s" requires global administrator privileges.', $table->name));
			}
		}
		$sourceId = (string) ($record['sourceId'] ?? '');
		if ('' === $sourceId) {
			throw new \InvalidArgumentException('Source table row key is missing.');
		}

		$rawFields = is_array($record['fields'] ?? null) ? $record['fields'] : [];
		$pkCols = $table->primaryKeyColumns;
		$singlePk = $table->getSinglePrimaryKey();

		$values = [];
		foreach ($table->getExportableColumns() as $col) {
			if (SiteTransferCatalog::isSensitiveName($col->name)) {
				continue;
			}
			if ($table->autoIncrementPrimaryKey && in_array($col->name, $pkCols, true)) {
				continue;
			}
			if (array_key_exists($col->name, $rawFields)) {
				$values[$col->name] = $this->normalizeTableColumnValue($rawFields[$col->name], $col->type);
			}
		}

		if (TableExportPolicy::SITE_SCOPED === $table->exportPolicy && null !== $table->siteColumn) {
			$values[$table->siteColumn] = (int) $destinationSiteId;
		}

		foreach ($table->foreignKeys as $fk) {
			if (!array_key_exists($fk->column, $values) || null === $values[$fk->column]) {
				continue;
			}
			$sourceFk = (string) $values[$fk->column];
			$targetTable = $fk->getTargetTableName();
			if (null !== $targetTable) {
				$mapped = $this->findTableRowMap($sourceInstanceId, $sourceSiteId, $targetTable, $sourceFk, $destinationSiteId);
			} else {
				$mapped = 'object' === $fk->targetType ?
					$this->findAnyObjectMap($sourceInstanceId, $sourceSiteId, $sourceFk, $destinationSiteId) :
					$this->findMapped($sourceInstanceId, $sourceSiteId, $fk->targetType, $sourceFk, $destinationSiteId);
			}

			if (null === $mapped) {
				if ($fk->nullable) {
					$values[$fk->column] = null;
					$reportWarning('Unresolved foreign key reference set to null during table import.', [
						'table' => $table->name,
						'column' => $fk->column,
						'sourceId' => $sourceFk,
					]);
					continue;
				}

				throw new BatchMessageSkipped(sprintf('Required foreign key "%s.%s" referencing "%s" (#%s) was not mapped.', $table->name, $fk->column, $fk->targetType, $sourceFk));
			}

			$values[$fk->column] = ctype_digit((string) $mapped) ? (int) $mapped : $mapped;
		}

		$existingDestKey = $this->findTableRowMap($sourceInstanceId, $sourceSiteId, $table->name, $sourceId, $destinationSiteId);
		$schema = $table->autoQualifySchema ? trim($this->tableNames->getSchema()) : '';
		$tableRef = new Table($table->name, '' !== $schema ? $schema : null);

		$this->connection->beginTransaction();
		try {
			if (null !== $existingDestKey && null !== $singlePk) {
				if ([] !== $values) {
					$qb = $this->createTableQueryBuilder();
					$qb->update($tableRef)->withoutAudit();
					foreach ($values as $col => $val) {
						$qb->set($col, $qb->parameter($val, self::parameterTypeFor($val)));
					}
					$pkVal = ctype_digit($existingDestKey) ? (int) $existingDestKey : $existingDestKey;
					$qb->where($qb->expr()->eq($singlePk, $pkVal));
					if (TableExportPolicy::SITE_SCOPED === $table->exportPolicy && null !== $table->siteColumn) {
						$qb->andWhere($qb->expr()->eq($table->siteColumn, (int) $destinationSiteId));
					}
					$qb->executeStatement();
				}
				$destKey = $existingDestKey;
			} elseif (null !== $existingDestKey) {
				$decodedPk = json_decode($existingDestKey, true);
				$nonPkValues = array_diff_key($values, array_fill_keys($pkCols, true));
				if (is_array($decodedPk) && count($decodedPk) === count($pkCols) && [] !== $nonPkValues) {
					$qb = $this->createTableQueryBuilder();
					$qb->update($tableRef)->withoutAudit();
					foreach ($nonPkValues as $col => $val) {
						$qb->set($col, $qb->parameter($val, self::parameterTypeFor($val)));
					}
					foreach ($pkCols as $idx => $pkCol) {
						$qb->andWhere($qb->expr()->eq($pkCol, $decodedPk[$idx]));
					}
					if (TableExportPolicy::SITE_SCOPED === $table->exportPolicy && null !== $table->siteColumn) {
						$qb->andWhere($qb->expr()->eq($table->siteColumn, (int) $destinationSiteId));
					}
					$qb->executeStatement();
				}
				$destKey = $existingDestKey;
			} else {
				if ([] === $values) {
					throw new \InvalidArgumentException(sprintf('Cannot insert empty row into table "%s".', $table->name));
				}
				$qb = $this->createTableQueryBuilder();
				$qb->insert($tableRef)->withoutAudit();
				foreach ($values as $col => $val) {
					$qb->setValue($col, $qb->parameter($val, self::parameterTypeFor($val)));
				}
				if (null !== $singlePk && $table->autoIncrementPrimaryKey && $qb instanceof PostgreSQLQueryBuilder) {
					$qb->returning($singlePk);
					$destKey = (string) $qb->executeQuery()->fetchOne();
				} else {
					$qb->executeStatement();
					$destKey = null !== $singlePk ?
						(string) ($values[$singlePk] ?? $sourceId) :
						json_encode(
							array_map(static fn (string $pkCol): mixed => $values[$pkCol] ?? null, $pkCols),
							JSON_THROW_ON_ERROR,
						);
				}
			}

			$this->storeTableRowMap($sourceInstanceId, $sourceSiteId, $table->name, $sourceId, $destinationSiteId, $destKey);
			$this->connection->commit();
			$this->eventDispatcher?->dispatch(new SiteTransferTableRowImportedEvent($table->name, (int) $destinationSiteId));
		} catch (\Throwable $exception) {
			if ($this->connection->isTransactionActive()) {
				$this->connection->rollBack();
			}
			throw $exception;
		}
	}

	private static function parameterTypeFor(mixed $value): ParameterType
	{
		return match (true) {
			null === $value => ParameterType::NULL,
			is_bool($value) => ParameterType::BOOLEAN,
			is_int($value) => ParameterType::INTEGER,
			default => ParameterType::STRING,
		};
	}

	private function createTableQueryBuilder(): \iikiti\CMS\Query\QueryBuilder
	{
		if (null !== $this->queryBuilderFactory) {
			return $this->queryBuilderFactory->create();
		}

		throw new \LogicException('QueryBuilderFactory is required to import registered table rows.');
	}

	private function normalizeTableColumnValue(mixed $value, string $type): mixed
	{
		if (null === $value) {
			return null;
		}
		if (Types::JSON === $type && is_array($value)) {
			return json_encode($value, JSON_THROW_ON_ERROR);
		}
		if (Types::BOOLEAN === $type) {
			return (bool) $value;
		}

		return $value;
	}

	private function findAnyObjectMap(string $sourceInstanceId, string $sourceSiteId, string $sourceId, string $destinationSiteId): ?string
	{
		$found = $this->connection->fetchOne(
			$this->sql('SELECT destination_object_id FROM site_transfer_object_map WHERE source_instance_id = :instance AND source_site_id = :sourceSite AND source_object_id = :sourceId AND destination_site_id = :destinationSite LIMIT 1'),
			['instance' => $sourceInstanceId, 'sourceSite' => $sourceSiteId, 'sourceId' => $sourceId, 'destinationSite' => $destinationSiteId],
		);

		return false === $found ? null : (string) $found;
	}

	private function findTableRowMap(string $sourceInstanceId, string $sourceSiteId, string $tableName, string $sourceRowKey, string $destinationSiteId): ?string
	{
		$found = $this->connection->fetchOne(
			$this->sql('SELECT destination_row_key FROM site_transfer_table_row_map WHERE source_instance_id = :instance AND source_site_id = :sourceSite AND table_name = :tableName AND source_row_key = :sourceKey AND destination_site_id = :destinationSite LIMIT 1'),
			['instance' => $sourceInstanceId, 'sourceSite' => $sourceSiteId, 'tableName' => $tableName, 'sourceKey' => $sourceRowKey, 'destinationSite' => $destinationSiteId],
		);

		return false === $found ? null : (string) $found;
	}

	private function storeTableRowMap(string $sourceInstanceId, string $sourceSiteId, string $tableName, string $sourceRowKey, string $destinationSiteId, string $destinationRowKey): void
	{
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
		$this->connection->executeStatement(
			$this->sql(
				'INSERT INTO site_transfer_table_row_map (source_instance_id, source_site_id, table_name, source_row_key, destination_site_id, destination_row_key, created_at, updated_at) '.
				'VALUES (:instance, :sourceSite, :tableName, :sourceKey, :destinationSite, :destinationKey, :createdAt, :updatedAt) '.
				'ON CONFLICT (source_instance_id, source_site_id, table_name, source_row_key, destination_site_id) '.
				'DO UPDATE SET destination_row_key = EXCLUDED.destination_row_key, updated_at = EXCLUDED.updated_at',
			),
			[
				'instance' => $sourceInstanceId,
				'sourceSite' => $sourceSiteId,
				'tableName' => $tableName,
				'sourceKey' => $sourceRowKey,
				'destinationSite' => $destinationSiteId,
				'destinationKey' => $destinationRowKey,
				'createdAt' => $now,
				'updatedAt' => $now,
			],
		);
	}

	/** @param array<string,mixed> $record */
	private function importObject(array $record, string $sourceInstanceId, string $sourceSiteId, string $destinationSiteId, string $creatorId, IdentityMode $identityMode = IdentityMode::FRESH): void
	{
		$type = $record['type'] ?? null;
		if (!is_string($type) || !$this->catalog->isSupportedType($type) || !is_a($type, DbObject::class, true)) {
			throw new \InvalidArgumentException('Import object type is unsupported.');
		}
		$sourceId = (string) ($record['sourceId'] ?? '');
		if (!ctype_digit($sourceId)) {
			throw new \InvalidArgumentException('Source object ID is invalid.');
		}
		$existingId = $this->resolveExistingObjectId($record, $type, $sourceInstanceId, $sourceSiteId, $sourceId, $destinationSiteId, $identityMode);
		$metadata = $this->entityManager->getClassMetadata($type);
		$object = null === $existingId ? null : $this->entityManager->find($type, $existingId);
		$isNew = !$object instanceof DbObject;
		if ($isNew) {
			$object = $metadata->newInstance();
			if (!$object instanceof DbObject) {
				throw new \UnexpectedValueException('Mapped transfer type is not a CMS database object.');
			}
			$object->setProperties(new ArrayCollection());
			if (IdentityMode::PRESERVE === $identityMode && isset($record['uuid']) && is_string($record['uuid'])) {
				$normalizedUuid = strtolower(trim($record['uuid']));
				if (Uuid::isValid($normalizedUuid)) {
					$object->assignUuid($normalizedUuid);
				}
			}
		}
		if (Site::class === $type) {
			$object->setSiteId(0);
		} else {
			$object->setSiteId((int) $destinationSiteId);
			$object->setCreatorId((int) $creatorId);
		}
		if (isset($record['createdAt']) && is_string($record['createdAt'])) {
			$object->setCreatedDate(new \DateTimeImmutable($record['createdAt']));
		} elseif ($isNew) {
			$object->setCreatedDate(new \DateTimeImmutable());
		}
		foreach (($record['fields'] ?? []) as $field => $value) {
			if (!is_string($field) || in_array($field, ['id', 'uuid', 'site', 'creator_id'], true) || SiteTransferCatalog::isSensitiveName($field) || !$metadata->hasField($field)) {
				continue;
			}
			$mapping = $metadata->getFieldMapping($field);
			$value = $this->normalizeFieldValue($value, $mapping->type);
			$metadata->setFieldValue($object, $field, $value);
		}
		foreach (($record['properties'] ?? []) as $name => $value) {
			if (is_string($name) && !SiteTransferCatalog::isSensitiveName($name)) {
				$object->setProperty($name, $value);
			}
		}
		$importNow = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$this->sitePartitions?->ensurePartition('content_revisions', $object->getSiteId(), $importNow);
		$this->connection->beginTransaction();
		try {
			$this->entityManager->persist($object);
			$this->entityManager->flush();
			$this->storeMap($sourceInstanceId, $sourceSiteId, $type, $sourceId, $destinationSiteId, $object->getId());
			$this->syncRegistriesForImportedObject($object, $record);
			$this->recordImportRevision($object, $creatorId, $importNow);
			$this->connection->commit();
		} catch (\Throwable $exception) {
			$this->connection->rollBack();
			$this->entityManager->clear();
			throw $exception;
		} finally {
			$this->entityManager->clear();
		}
	}

	private function recordImportRevision(DbObject $object, string $creatorId, \DateTimeImmutable $now): void
	{
		if (null === $this->revisionRecorder || null === $this->revisionTargets || null === $object->getId()) {
			return;
		}
		$revisionType = $object instanceof Template ?
			'template' :
			($object instanceof \iikiti\CMS\Entity\Object\ReusableBlock ?
				'reusable_block' :
				($object instanceof Site ? 'site_home' : 'object'));
		$provider = $this->revisionTargets->get($revisionType);
		if (null === $provider) {
			return;
		}
		$snapshot = $provider->snapshot($object, RevisionState::Published);
		if ([] === ($snapshot->blocks ?? []) && [] === $snapshot->settings) {
			return;
		}
		$author = $this->entityManager->find(User::class, $creatorId);
		$this->revisionRecorder->record(
			$revisionType,
			$object,
			RevisionKind::Import,
			RevisionState::Published,
			$snapshot,
			$now,
			$creatorId,
			$author instanceof User ? $author->getUsername() : null,
		);
		$this->entityManager->flush();
	}

	/** @param array<string,mixed> $record
	 * @param array<string,mixed> $payload
	 */
	private function importAsset(array $record, array $payload, ?int $batchId, string $sourceInstanceId, string $sourceSiteId, string $destinationSiteId, string $creatorId, IdentityMode $identityMode = IdentityMode::FRESH): void
	{
		$assetInfo = $record['asset'] ?? null;
		if (!is_array($assetInfo)) {
			throw new \InvalidArgumentException('Digital asset metadata is missing.');
		}
		$type = $record['type'] ?? null;
		if (!is_string($type) || !$this->catalog->isSupportedType($type) || !is_subclass_of($type, AbstractDigitalAsset::class)) {
			throw new \InvalidArgumentException('Digital asset subtype is unsupported.');
		}
		$sourceId = (string) ($assetInfo['id'] ?? $record['sourceId'] ?? '');
		$targetSite = $this->sites->find($destinationSiteId);
		if (!$targetSite instanceof Site) {
			throw new \InvalidArgumentException('Destination site no longer exists.');
		}
		$existingId = $this->resolveExistingObjectId($record, $type, $sourceInstanceId, $sourceSiteId, $sourceId, $destinationSiteId, $identityMode);
		$existing = null === $existingId ? null : $this->entityManager->find($type, $existingId);
		$mimeType = strtolower((string) ($assetInfo['mimeType'] ?? 'application/octet-stream'));
		$trimmedTitle = trim((string) ($assetInfo['title'] ?? 'Imported asset'));
		$title = '' !== $trimmedTitle ? $trimmedTitle : 'Imported asset';
		$externalUri = $assetInfo['externalUri'] ?? null;
		$isUploaded = is_subclass_of($type, UploadedDigitalAsset::class);
		if ($isUploaded !== (bool) ($assetInfo['uploaded'] ?? false)) {
			throw new \InvalidArgumentException('Digital asset subtype does not match its source metadata.');
		}
		if (!$isUploaded) {
			if (!is_string($externalUri) || null === UriHelper::parseAbsoluteAuthorityUrl($externalUri, ['https'], allowCredentials: false, allowQuery: false, allowFragment: false)) {
				throw new BatchMessageSkipped('External asset URL is unavailable or contains credentials.');
			}
		}
		$storageKey = null;
		$size = null;
		$checksum = null;
		if ($isUploaded) {
			if (!$this->mimeRegistry->isAllowed($mimeType)) {
				throw new \InvalidArgumentException('Source asset MIME type is not supported for upload.');
			}
			$maxAssetBytes = $this->mimeRegistry->maxBytesFor($mimeType);
			if (null === $batchId) {
				throw new \InvalidArgumentException('Uploaded digital assets require a batch job for credentialed download.');
			}
			$token = $this->credentials->get($batchId);
			$response = $this->remote->downloadAsset((string) $payload['sourceUrl'], (string) $payload['exportId'], $sourceId, $token);
			$headers = $response->getHeaders(false);
			$declaredSize = isset($headers['content-length'][0]) ? (int) $headers['content-length'][0] : null;
			if (null !== $declaredSize && ($declaredSize < 1 || $declaredSize > $maxAssetBytes)) {
				throw new \InvalidArgumentException(sprintf('Source asset is outside the supported 1–%d byte size range.', $maxAssetBytes));
			}
			$tempPath = $this->storage->createTemporaryPath($mimeType);
			$handle = fopen($tempPath, 'wb');
			if (false === $handle) {
				@unlink($tempPath);
				throw new \RuntimeException('Unable to prepare protected temporary asset storage.');
			}
			try {
				$bytes = 0;
				foreach ($this->remote->stream($response) as $chunk) {
					if ($chunk->isTimeout()) {
						continue;
					}
					$contents = $chunk->getContent();
					$bytes += strlen($contents);
					if ($bytes > $maxAssetBytes) {
						throw new \InvalidArgumentException(sprintf('Source asset exceeds the %d byte transfer limit.', $maxAssetBytes));
					}
					if (strlen($contents) !== fwrite($handle, $contents)) {
						throw new \RuntimeException('Unable to write the streamed asset to protected temporary storage.');
					}
				}
				fflush($handle);
			} catch (\Throwable $exception) {
				@unlink($tempPath);
				throw $exception;
			} finally {
				fclose($handle);
			}
			try {
				$actualMime = new \finfo(FILEINFO_MIME_TYPE)->file($tempPath);
				if ($bytes < 1 || $actualMime !== $mimeType || (isset($assetInfo['size']) && (int) $assetInfo['size'] !== $bytes)) {
					throw new \InvalidArgumentException('Source asset content does not match its declared size or MIME type.');
				}
				$checksum = hash_file('sha256', $tempPath);
				if (is_string($assetInfo['checksum'] ?? null) && !hash_equals($assetInfo['checksum'], (string) $checksum)) {
					throw new \InvalidArgumentException('Source asset checksum verification failed.');
				}
				$storageKey = $this->storage->storeTemporaryFile($tempPath, $mimeType);
				$size = $bytes;
			} catch (\Throwable $exception) {
				@unlink($tempPath);
				throw $exception;
			}
		}

		$oldStorageKey = $existing instanceof AbstractDigitalAsset ? $existing->getStorageKey() : null;
		if ($existing instanceof AbstractDigitalAsset && $existing::class === $type) {
			$asset = $existing;
			$asset->setTitle($title)->setMimeType($mimeType);
		} elseif (is_subclass_of($type, UploadedDigitalAsset::class)) {
			$asset = new UploadedDigitalAsset($title, $mimeType, bin2hex(random_bytes(32)));
		} elseif (is_subclass_of($type, ExternalDigitalAsset::class)) {
			$asset = new ExternalDigitalAsset($title, $mimeType, bin2hex(random_bytes(32)));
		} else {
			throw new \InvalidArgumentException('Unsupported digital asset subtype.');
		}
		if (!$existing instanceof AbstractDigitalAsset && IdentityMode::PRESERVE === $identityMode && isset($record['uuid']) && is_string($record['uuid']) && Uuid::isValid($record['uuid'])) {
			$asset->assignUuid($record['uuid']);
		}
		$asset->setSiteId((int) $destinationSiteId);
		$asset->setCreatorId((int) $creatorId);
		$asset->setCreatedDate(new \DateTimeImmutable());
		$asset->setAccessSites([$targetSite]);
		$asset->setVisibility(in_array($assetInfo['visibility'] ?? 'private', ['private', 'public'], true) ? $assetInfo['visibility'] : 'private');
		$asset->setOriginalName(isset($assetInfo['originalName']) ? (string) $assetInfo['originalName'] : null);
		$asset->setExternalUri(is_string($externalUri) ? $externalUri : null);
		if (null !== $storageKey) {
			$asset->setStorageKey($storageKey)->setSize($size)->setChecksum(false !== $checksum ? $checksum : null);
		}
		$asset->setProcessingStatus('complete');
		foreach (($record['properties'] ?? []) as $name => $value) {
			if (is_string($name) && !SiteTransferCatalog::isSensitiveName($name)) {
				$asset->setProperty($name, $value);
			}
		}
		try {
			$this->connection->beginTransaction();
			$this->entityManager->persist($asset);
			$this->entityManager->flush();
			$this->storeMap($sourceInstanceId, $sourceSiteId, $type, $sourceId, $destinationSiteId, $asset->getId());
			$this->connection->commit();
			$this->entityManager->clear();
			if (null !== $oldStorageKey && $oldStorageKey !== $storageKey) {
				$this->storage->delete($oldStorageKey);
			}
		} catch (\Throwable $exception) {
			if ($this->connection->isTransactionActive()) {
				$this->connection->rollBack();
			}
			$this->entityManager->clear();
			if (null !== $storageKey) {
				$this->storage->delete($storageKey);
			}
			throw $exception;
		}
	}

	/** @param array<string,mixed> $payload */
	private function resolveIdentityMode(array $payload): IdentityMode
	{
		$raw = $payload['identityMode'] ?? null;
		if ($raw instanceof IdentityMode) {
			return $raw;
		}
		if (is_string($raw)) {
			return IdentityMode::tryFrom(strtolower(trim($raw))) ?? IdentityMode::FRESH;
		}

		return IdentityMode::FRESH;
	}

	/**
	 * Resolves an existing local object ID by UUID first in PRESERVE mode (failing
	 * closed on cross-type or cross-site UUID collisions), falling back to the
	 * legacy `site_transfer_object_map`.
	 *
	 * @param array<string,mixed>    $record
	 * @param class-string<DbObject> $type
	 */
	private function resolveExistingObjectId(
		array $record,
		string $type,
		string $sourceInstanceId,
		string $sourceSiteId,
		string $sourceId,
		string $destinationSiteId,
		IdentityMode $identityMode,
	): int|string|null {
		if (IdentityMode::PRESERVE === $identityMode && isset($record['uuid']) && is_string($record['uuid']) && Uuid::isValid($record['uuid'])) {
			$uuid = strtolower(trim($record['uuid']));
			$row = $this->connection->fetchAssociative(
				$this->sql('SELECT id, type, site_id FROM object_lookup WHERE uuid = :uuid LIMIT 1'),
				['uuid' => $uuid],
			);
			if (is_array($row)) {
				$baseMetadata = $this->entityManager->getClassMetadata(DbObject::class);
				$expectedDiscriminator = array_search($type, $baseMetadata->discriminatorMap, true);
				if (false === $expectedDiscriminator) {
					throw new \InvalidArgumentException(sprintf('Object type "%s" is not mapped in the DbObject discriminator map.', $type));
				}
				if ((string) $row['type'] !== (string) $expectedDiscriminator) {
					throw new \InvalidArgumentException(sprintf('UUID "%s" already exists with type "%s" (expected "%s").', $uuid, (string) $row['type'], (string) $expectedDiscriminator));
				}
				$expectedSiteId = (Site::class === $type || !$type::SITE_SPECIFIC) ? 0 : (int) $destinationSiteId;
				if ((int) $row['site_id'] !== $expectedSiteId) {
					throw new \InvalidArgumentException(sprintf('UUID "%s" already exists in site %d (expected site %d).', $uuid, (int) $row['site_id'], $expectedSiteId));
				}

				return (int) $row['id'];
			}
		}

		return $this->findMapped($sourceInstanceId, $sourceSiteId, $type, $sourceId, $destinationSiteId);
	}

	private function findMapped(string $instanceId, string $sourceSiteId, string $type, string $sourceId, string $destinationSiteId): int|string|null
	{
		$id = $this->connection->fetchOne(
			$this->sql(' SELECT destination_object_id FROM site_transfer_object_map WHERE source_instance_id = :instance AND source_site_id = :sourceSite AND source_object_type = :type AND source_object_id = :sourceId AND destination_site_id = :destinationSite'),
			['instance' => $instanceId, 'sourceSite' => $sourceSiteId, 'type' => $type, 'sourceId' => $sourceId, 'destinationSite' => $destinationSiteId],
		);

		return false === $id ? null : $id;
	}

	private function storeMap(string $instanceId, string $sourceSiteId, string $type, string $sourceId, string $destinationSiteId, int|string|null $destinationObjectId): void
	{
		if (null === $destinationObjectId) {
			throw new \LogicException('Imported object must be persisted before mapping its source ID.');
		}
		$this->connection->executeStatement(
			$this->sql(' INSERT INTO site_transfer_object_map (source_instance_id, source_site_id, source_object_type, source_object_id, destination_site_id, destination_object_id, created_at, updated_at) VALUES (:instance, :sourceSite, :type, :sourceId, :destinationSite, :destinationId, :now, :now) ON CONFLICT (source_instance_id, source_site_id, source_object_type, source_object_id, destination_site_id) DO UPDATE SET destination_object_id = EXCLUDED.destination_object_id, updated_at = EXCLUDED.updated_at'),
			['instance' => $instanceId, 'sourceSite' => $sourceSiteId, 'type' => $type, 'sourceId' => $sourceId, 'destinationSite' => $destinationSiteId, 'destinationId' => $destinationObjectId, 'now' => new \DateTimeImmutable()->format('Y-m-d H:i:s')],
		);
	}

	private function normalizeFieldValue(mixed $value, string $type): mixed
	{
		if (null === $value) {
			return null;
		}
		if (str_contains($type, 'datetime') || str_contains($type, 'date')) {
			return $value instanceof \DateTimeInterface ? $value : new \DateTimeImmutable((string) $value);
		}
		if (in_array($type, [Types::INTEGER, Types::SMALLINT], true)) {
			return (int) $value;
		}
		if (Types::BOOLEAN === $type) {
			return (bool) $value;
		}
		if (Types::STRING === $type || Types::TEXT === $type) {
			return (string) $value;
		}

		return $value;
	}

	/**
	 * @param array<mixed>                                 $values
	 * @param list<array{property:string,sourceId:string}> $unresolved
	 *
	 * @return array<mixed>
	 */
	private function remapKnownReferences(array $values, string $instanceId, string $sourceSiteId, string $destinationSiteId, array &$unresolved): array
	{
		$knownReferenceKeys = ['assetid', 'objectid', 'pageid', 'templateid', 'shellid', 'parentid', 'componentid', 'taxonomyid', 'termid', 'menuid', 'targetid'];
		foreach ($values as $key => $value) {
			if (is_array($value)) {
				$values[$key] = $this->remapKnownReferences($value, $instanceId, $sourceSiteId, $destinationSiteId, $unresolved);
				continue;
			}
			if (!is_string($key)) {
				continue;
			}
			$normalizedKey = strtolower(str_replace('_', '', $key));
			if ('siteid' === $normalizedKey && is_scalar($value) && (string) $value === $sourceSiteId) {
				$values[$key] = $destinationSiteId;
				continue;
			}
			if (!in_array($normalizedKey, $knownReferenceKeys, true) || (!is_int($value) && !(is_string($value) && ctype_digit($value)))) {
				continue;
			}
			$mappedId = $this->connection->fetchOne(
				$this->sql(' SELECT destination_object_id FROM site_transfer_object_map WHERE source_instance_id = :instance AND source_site_id = :sourceSite AND source_object_id = :sourceId AND destination_site_id = :destinationSite LIMIT 1'),
				['instance' => $instanceId, 'sourceSite' => $sourceSiteId, 'sourceId' => (string) $value, 'destinationSite' => $destinationSiteId],
			);
			if (false === $mappedId) {
				$unresolved[] = ['property' => $key, 'sourceId' => (string) $value];
				if ('targetid' === $normalizedKey) {
					$values[$key] = null;
				}
				continue;
			}
			$values[$key] = $mappedId;
		}

		return $values;
	}

	/** @param array<string,mixed> $record */
	private function syncRegistriesForImportedObject(DbObject $object, array $record): void
	{
		$objectId = (int) ($object->getId() ?? 0);
		$siteId = (int) $object->getSiteId();
		if ($objectId <= 0) {
			return;
		}

		if ($object instanceof Page) {
			$this->connection->executeStatement($this->sql('DELETE FROM page_route_paths WHERE page_id = :id'), ['id' => $objectId]);
			$path = trim($object->getPagePath() ?? '', '/');
			if ('' !== $path) {
				$this->connection->executeStatement(
					$this->sql('INSERT INTO page_route_paths (site_id, page_id, path) VALUES (:siteId, :pageId, :path) ON CONFLICT (site_id, path) DO UPDATE SET page_id = EXCLUDED.page_id'),
					['siteId' => $siteId, 'pageId' => $objectId, 'path' => $path],
				);
			}
		} elseif ($object instanceof CustomContentEntry) {
			$this->connection->executeStatement($this->sql('DELETE FROM custom_content_route_paths WHERE entry_id = :id'), ['id' => $objectId]);
			$path = trim($object->getPath() ?? '', '/');
			if ('' !== $path) {
				$this->connection->executeStatement(
					$this->sql('INSERT INTO custom_content_route_paths (site_id, entry_id, path) VALUES (:siteId, :entryId, :path) ON CONFLICT (site_id, path) DO UPDATE SET entry_id = EXCLUDED.entry_id'),
					['siteId' => $siteId, 'entryId' => $objectId, 'path' => $path],
				);
			}
		} elseif ($object instanceof Taxonomy) {
			$slug = $object->getSlug() ?? '';
			if ('' !== $slug) {
				$this->connection->executeStatement($this->sql('DELETE FROM taxonomy_slug_registry WHERE taxonomy_id = :id'), ['id' => $objectId]);
				$this->connection->executeStatement(
					$this->sql('INSERT INTO taxonomy_slug_registry (site_id, taxonomy_id, slug) VALUES (:siteId, :taxId, :slug) ON CONFLICT (site_id, slug) DO UPDATE SET taxonomy_id = EXCLUDED.taxonomy_id'),
					['siteId' => $siteId, 'taxId' => $objectId, 'slug' => $slug],
				);
			}
		} elseif ($object instanceof TaxonomyTerm) {
			$slug = $object->getSlug() ?? '';
			$taxId = $object->getTaxonomyId();
			if ('' !== $slug && $taxId > 0) {
				$this->connection->executeStatement($this->sql('DELETE FROM taxonomy_term_slug_registry WHERE term_id = :id'), ['id' => $objectId]);
				$this->connection->executeStatement(
					$this->sql('INSERT INTO taxonomy_term_slug_registry (site_id, taxonomy_id, term_id, slug) VALUES (:siteId, :taxId, :termId, :slug) ON CONFLICT (site_id, taxonomy_id, slug) DO UPDATE SET term_id = EXCLUDED.term_id'),
					['siteId' => $siteId, 'taxId' => $taxId, 'termId' => $objectId, 'slug' => $slug],
				);
			}
		} elseif ($object instanceof ContentTypeDefinition) {
			$slug = $object->getSlug();
			if ('' !== $slug) {
				$this->connection->executeStatement($this->sql('DELETE FROM content_type_slug_registry WHERE content_type_id = :id'), ['id' => $objectId]);
				$this->connection->executeStatement(
					$this->sql('INSERT INTO content_type_slug_registry (content_type_id, site_id, slug) VALUES (:ctId, :siteId, :slug) ON CONFLICT (site_id, slug) DO UPDATE SET content_type_id = EXCLUDED.content_type_id'),
					['ctId' => $objectId, 'siteId' => $siteId, 'slug' => $slug],
				);
			}
		} elseif ($object instanceof NavigationMenu) {
			$slug = $object->getSlug() ?? '';
			if ('' !== $slug) {
				$this->connection->executeStatement($this->sql('DELETE FROM navigation_menu_slug_registry WHERE menu_id = :id'), ['id' => $objectId]);
				$this->connection->executeStatement(
					$this->sql('INSERT INTO navigation_menu_slug_registry (site_id, menu_id, slug) VALUES (:siteId, :menuId, :slug) ON CONFLICT (site_id, slug) DO UPDATE SET menu_id = EXCLUDED.menu_id'),
					['siteId' => $siteId, 'menuId' => $objectId, 'slug' => $slug],
				);
			}
			$this->connection->executeStatement($this->sql('DELETE FROM navigation_menu_location_registry WHERE menu_id = :id'), ['id' => $objectId]);
			$location = $object->getLocation();
			if (null !== $location && '' !== $location) {
				// Clear menu_location on any displaced menu in objects so objects stays in sync with the registry.
				$this->connection->executeStatement(
					$this->sql('UPDATE object_lookup SET menu_location = NULL WHERE site_id = :siteId AND menu_location = :location AND id <> :menuId'),
					['siteId' => $siteId, 'location' => $location, 'menuId' => $objectId],
				);
				$this->connection->executeStatement(
					$this->sql('INSERT INTO navigation_menu_location_registry (site_id, menu_id, location) VALUES (:siteId, :menuId, :location) ON CONFLICT (site_id, location) DO UPDATE SET menu_id = EXCLUDED.menu_id'),
					['siteId' => $siteId, 'menuId' => $objectId, 'location' => $location],
				);
			}
		}

		if (is_array($record['taxonomyTermIds'] ?? null)) {
			$termIds = array_values(array_unique(array_filter(array_map('intval', $record['taxonomyTermIds']), static fn (int $id): bool => $id > 0)));
			if (null !== $this->taxonomyService) {
				$this->taxonomyService->assignTermsToObject($object, $termIds);
			}
		}
	}

	private function sql(string $sql): string
	{
		return $this->tableNames->qualifySql($sql);
	}
}
