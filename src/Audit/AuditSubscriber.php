<?php

declare(strict_types=1);

namespace iikiti\CMS\Audit;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;
use Doctrine\ORM\PersistentCollection;
use Doctrine\ORM\UnitOfWork;
use iikiti\CMS\Entity\AuditLogEntry;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\ApiToken;
use iikiti\CMS\Entity\ObjectProperty;
use iikiti\CMS\Query\Table\TableDefinition;
use iikiti\CMS\Query\Table\TableRegistry;
use iikiti\CMS\Transfer\SiteTransferCatalog;

/**
 * Automatically logs entity lifecycle changes to the audit log.
 *
 * Hooks into Doctrine's {@see Events::onFlush} event to capture inserts,
 * updates, and deletes with their before/after state. The {@see AuditLogger}
 * service records each change.
 *
 * Audit log entries themselves are excluded from logging to prevent recursion.
 * Because these log entries are persisted during onFlush (before SQL is
 * executed), they must not call flush() again — doing so would re-trigger
 * onFlush and create an infinite loop. Passing $flush=false lets the outer
 * flush() persist both the original entities and the audit entries.
 */
#[AsDoctrineListener(event: Events::onFlush, priority: 500)]
class AuditSubscriber
{
	private const MAX_AUDIT_VALUE_LENGTH = 4096;

	public function __construct(
		private readonly AuditLogger $auditLogger,
		private readonly ?TableRegistry $tableRegistry = null,
	) {
	}

	/**
	 * Entities recorded explicitly through AuditRecorder with a meaningful
	 * summary. The subscriber skips them so the log does not repeat the same
	 * change as a second, less useful row.
	 *
	 * @var list<class-string>
	 */
	private const EXPLICITLY_RECORDED = [
		ApiToken::class,
	];

	public function onFlush(OnFlushEventArgs $args): void
	{
		$entityManager = $args->getObjectManager();
		$unitOfWork = $entityManager->getUnitOfWork();

		$this->logInsertions($entityManager, $unitOfWork);
		$this->logUpdates($entityManager, $unitOfWork);
		$this->logDeletions($entityManager, $unitOfWork);

		// Entities persisted above (audit log entries) were not part of the
		// changesets computed before onFlush was dispatched. Recompute so the
		// outer flush() can insert them with proper column data.
		$unitOfWork->computeChangeSets();
	}

	private function logInsertions(EntityManagerInterface $entityManager, UnitOfWork $unitOfWork): void
	{
		foreach ($unitOfWork->getScheduledEntityInsertions() as $entity) {
			if ($this->isIgnored($entity, $entityManager)) {
				continue;
			}

			$type = $this->getShortType($entity);
			[$objectId, $recordKey] = $this->resolveEntityIdentity($entity, $entityManager);
			$context = ['source' => 'doctrine_listener'];
			if (null !== $recordKey) {
				$context['record_key'] = $recordKey;
			}
			$this->auditLogger->log(
				'created',
				$type,
				$objectId,
				null,
				$this->extractState($entity, $entityManager),
				'user',
				$context,
				false,
				sprintf('Created %s%s', $type, $this->idSuffix($objectId, $recordKey)),
			);
		}
	}

	private function logUpdates(EntityManagerInterface $entityManager, UnitOfWork $unitOfWork): void
	{
		foreach ($unitOfWork->getScheduledEntityUpdates() as $entity) {
			if ($this->isIgnored($entity, $entityManager)) {
				continue;
			}

			$changeSet = $unitOfWork->getEntityChangeSet($entity);
			$realClass = $this->realEntityClass($entity, $entityManager);
			$tableDef = $this->tableRegistry?->findByEntityClass($realClass);
			$beforeState = $this->extractOldState($entity, $changeSet, $entityManager, $tableDef);
			$afterState = $this->extractNewState($entity, $changeSet, $entityManager, $tableDef);

			$type = $this->getShortType($entity, $realClass);
			[$objectId, $recordKey] = $this->resolveEntityIdentity($entity, $entityManager);
			$context = [
				'source' => 'doctrine_listener',
				'changes' => $entity instanceof ObjectProperty && $entity->isSecret() ? [] : $this->flattenChangeSet($entity, $changeSet, $entityManager, $tableDef),
			];
			if (null !== $recordKey) {
				$context['record_key'] = $recordKey;
			}
			$this->auditLogger->log(
				'updated',
				$type,
				$objectId,
				$beforeState,
				$afterState,
				'user',
				$context,
				false,
				sprintf('Updated %s%s', $type, $this->idSuffix($objectId, $recordKey)),
			);
		}
	}

	private function logDeletions(EntityManagerInterface $entityManager, UnitOfWork $unitOfWork): void
	{
		foreach ($unitOfWork->getScheduledEntityDeletions() as $entity) {
			if ($this->isIgnored($entity, $entityManager)) {
				continue;
			}

			$type = $this->getShortType($entity);
			[$objectId, $recordKey] = $this->resolveEntityIdentity($entity, $entityManager);
			$context = ['source' => 'doctrine_listener'];
			if (null !== $recordKey) {
				$context['record_key'] = $recordKey;
			}
			$this->auditLogger->log(
				'deleted',
				$type,
				$objectId,
				$this->extractState($entity, $entityManager),
				null,
				'user',
				$context,
				false,
				$this->describeDeletion($entity, $type, $objectId, $recordKey),
			);
		}
	}

	/**
	 * Builds a readable summary for a deletion. Properties get a specific
	 * sentence naming the property; other entities use the type and id.
	 */
	private function describeDeletion(object $entity, string $type, int|string|null $objectId, mixed $recordKey): string
	{
		if ($entity instanceof ObjectProperty) {
			$name = $entity->getName();
			$owner = $entity->getObject();
			$ownerId = $owner instanceof DbObject ? $owner->getId() : '?';

			return sprintf('Deleted property "%s" from object %s', $name, $ownerId);
		}

		$suffix = $this->idSuffix($objectId, $recordKey);

		return '' === $suffix ?
			sprintf('Deleted %s', $type) :
			sprintf('Deleted %s%s', $type, $suffix);
	}

	private function isIgnored(object $entity, EntityManagerInterface $entityManager): bool
	{
		if ($entity instanceof AuditLogEntry) {
			return true;
		}

		$realClass = $this->realEntityClass($entity, $entityManager);
		if (true === $this->tableRegistry?->isAuditDisabledByEntityClass($realClass)) {
			return true;
		}

		foreach (self::EXPLICITLY_RECORDED as $class) {
			if ($entity instanceof $class) {
				return true;
			}
		}

		return false;
	}

	private function realEntityClass(object $entity, EntityManagerInterface $entityManager): string
	{
		try {
			return $entityManager->getClassMetadata($entity::class)->getName();
		} catch (\Throwable) {
			$class = $entity::class;
			$pos = strrpos($class, '\\__CG__\\');

			return false !== $pos ? substr($class, $pos + 8) : $class;
		}
	}

	/**
	 * @return array{0: int|string|null, 1: mixed} [numeric objectId or null, non-numeric/composite recordKey or null]
	 */
	private function resolveEntityIdentity(object $entity, EntityManagerInterface $entityManager): array
	{
		if ($entity instanceof DbObject) {
			return [$entity->getId(), null];
		}

		try {
			$metadata = $entityManager->getClassMetadata($entity::class);
			$ids = $metadata->getIdentifierValues($entity);
		} catch (\Throwable) {
			return [null, null];
		}

		if ([] === $ids) {
			return [null, null];
		}
		if (1 === count($ids)) {
			$val = reset($ids);
			if (is_int($val) || (is_string($val) && ctype_digit($val))) {
				return [$val, null];
			}

			return [null, is_scalar($val) ? (string) $val : null];
		}

		$normalized = [];
		foreach ($ids as $k => $v) {
			$normalized[$k] = is_scalar($v) ? (string) $v : null;
		}

		return [null, $normalized];
	}

	private function idSuffix(int|string|null $objectId, mixed $recordKey = null): string
	{
		if (null !== $objectId) {
			return ' '.$objectId;
		}
		if (is_string($recordKey) && '' !== $recordKey) {
			return ' '.$recordKey;
		}

		return '';
	}

	private function getShortType(object $entity, ?string $realClass = null): string
	{
		$parts = explode('\\', $realClass ?? $entity::class);

		return array_last($parts);
	}

	/**
	 * @return array<string,mixed>|null
	 */
	private function extractState(object $entity, EntityManagerInterface $entityManager): ?array
	{
		if ($entity instanceof ObjectProperty) {
			return [
				'name' => $entity->getName(),
				'secret' => $entity->isSecret(),
				'value' => $entity->isSecret() ? '[REDACTED]' : self::normalizeAuditValue($entity->getValue()),
			];
		}

		if ($entity instanceof DbObject) {
			$state = [
				'id' => $entity->getId(),
				'type' => $entity->getType(),
			];

			foreach ($entity->getProperties() as $property) {
				if ($property->isSecret() || SiteTransferCatalog::isSensitiveName($property->getName())) {
					continue;
				}
				$state[$property->getName()] = self::normalizeAuditValue($property->getValue());
			}

			return $state;
		}

		// Non-DbObject Doctrine ORM entity: extract mapped scalar/JSON fields with redaction & size cap.
		try {
			$metadata = $entityManager->getClassMetadata($entity::class);
		} catch (\Throwable) {
			return null;
		}
		$tableDef = $this->tableRegistry?->findByEntityClass($metadata->getName());
		$state = [];
		foreach ($metadata->fieldMappings as $field => $mapping) {
			$columnName = $mapping->columnName;
			if (($tableDef?->isColumnSensitive($columnName) ?? false) || SiteTransferCatalog::isSensitiveName($field) || SiteTransferCatalog::isSensitiveName($columnName)) {
				$state[$field] = '[REDACTED]';
				continue;
			}
			$state[$field] = self::normalizeAuditValue($metadata->getFieldValue($entity, $field));
		}

		return [] === $state ? null : $state;
	}

	/**
	 * @param array<string,PersistentCollection<int|string,object>|array<int,mixed>> $changeSet
	 *
	 * @return array<string,mixed>|null
	 */
	private function extractOldState(object $entity, array $changeSet, EntityManagerInterface $entityManager, ?TableDefinition $tableDef = null): ?array
	{
		if ([] === $changeSet) {
			return null;
		}

		$old = [];
		foreach ($changeSet as $field => $changes) {
			if (!is_array($changes)) {
				continue;
			}
			if ($this->isFieldSensitive($entity, $field, $entityManager, $tableDef)) {
				$old[$field] = '[REDACTED]';
				continue;
			}
			$old[$field] = self::normalizeAuditValue($changes[0] ?? null);
		}

		return [] === $old ? null : $old;
	}

	/**
	 * @param array<string,PersistentCollection<int|string,object>|array<int,mixed>> $changeSet
	 *
	 * @return array<string,mixed>|null
	 */
	private function extractNewState(object $entity, array $changeSet, EntityManagerInterface $entityManager, ?TableDefinition $tableDef = null): ?array
	{
		if ([] === $changeSet) {
			return null;
		}

		$new = [];
		foreach ($changeSet as $field => $changes) {
			if (!is_array($changes)) {
				continue;
			}
			if ($this->isFieldSensitive($entity, $field, $entityManager, $tableDef)) {
				$new[$field] = '[REDACTED]';
				continue;
			}
			$new[$field] = self::normalizeAuditValue($changes[1] ?? null);
		}

		return [] === $new ? null : $new;
	}

	private function isFieldSensitive(object $entity, string $field, EntityManagerInterface $entityManager, ?TableDefinition $tableDef): bool
	{
		if ($entity instanceof ObjectProperty && $entity->isSecret() && 'value' === $field) {
			return true;
		}
		if (SiteTransferCatalog::isSensitiveName($field)) {
			return true;
		}
		if (null !== $tableDef) {
			if ($tableDef->isColumnSensitive($field)) {
				return true;
			}
			try {
				$metadata = $entityManager->getClassMetadata($entity::class);
				if ($metadata->hasField($field)) {
					$columnName = $metadata->getColumnName($field);
					if ($tableDef->isColumnSensitive($columnName) || SiteTransferCatalog::isSensitiveName($columnName)) {
						return true;
					}
				}
			} catch (\Throwable) {
				// Best-effort metadata lookup.
			}
		}

		return false;
	}

	private static function normalizeAuditValue(mixed $value): mixed
	{
		if ($value instanceof \DateTimeInterface) {
			return $value->format(DATE_ATOM);
		}
		if ($value instanceof \BackedEnum) {
			return $value->value;
		}
		if (is_string($value) && strlen($value) > self::MAX_AUDIT_VALUE_LENGTH) {
			return substr($value, 0, self::MAX_AUDIT_VALUE_LENGTH).'...[truncated]';
		}
		if (is_array($value)) {
			$redacted = [];
			foreach ($value as $k => $v) {
				$redacted[$k] = is_string($k) && SiteTransferCatalog::isSensitiveName($k) ? '[REDACTED]' : self::normalizeAuditValue($v);
			}
			$encoded = json_encode($redacted);
			if (false !== $encoded && strlen($encoded) > self::MAX_AUDIT_VALUE_LENGTH) {
				return '[truncated array]';
			}

			return $redacted;
		}

		return $value;
	}

	/**
	 * @param array<string,PersistentCollection<int|string,object>|array<int,mixed>> $changeSet
	 *
	 * @return array<string,array{0:mixed,1:mixed}>
	 */
	private function flattenChangeSet(object $entity, array $changeSet, EntityManagerInterface $entityManager, ?TableDefinition $tableDef): array
	{
		$flattened = [];
		foreach ($changeSet as $field => $changes) {
			if (!is_array($changes)) {
				continue;
			}
			if ($this->isFieldSensitive($entity, $field, $entityManager, $tableDef)) {
				$flattened[$field] = ['[REDACTED]', '[REDACTED]'];
				continue;
			}
			$flattened[$field] = [
				self::normalizeAuditValue($changes[0] ?? null),
				self::normalizeAuditValue($changes[1] ?? null),
			];
		}

		return $flattened;
	}
}
