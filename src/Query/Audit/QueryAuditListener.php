<?php

declare(strict_types=1);

namespace iikiti\CMS\Query\Audit;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Audit\AuditContext;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Query\QueryType;
use iikiti\CMS\Query\Table\TableAuditPolicy;
use iikiti\CMS\Query\Table\TableDefinition;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Transfer\SiteTransferCatalog;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Automatically records audit log entries for QueryBuilder mutations on
 * auditable registered tables and bumps Block Editor cache generations for
 * block-queryable tables.
 */
final class QueryAuditListener
{
	private const MAX_VALUE_LENGTH = 4096;

	private bool $recording = false;

	public function __construct(
		private readonly AuditRecorder $auditRecorder,
		private readonly AuditContext $auditContext,
		#[Autowire(service: 'doctrine.dbal.default_connection')]
		private readonly Connection $connection,
		private readonly DatabaseTableNameResolver $tableNames,
		#[Autowire(service: 'cache.database')]
		private readonly ?CacheItemPoolInterface $databaseCache = null,
		#[Autowire('%kernel.environment%')]
		private readonly string $environment = 'prod',
	) {
	}

	public function onMutation(QueryMutationEvent $event): void
	{
		if ($event->table->blockQueryEnabled && null !== $this->databaseCache) {
			$this->bumpBlockQueryGeneration($event->table->name);
		}

		if ($this->recording || TableAuditPolicy::DISABLED === $event->table->auditPolicy) {
			return;
		}
		if (QueryType::SELECT === $event->queryType) {
			return;
		}
		if (QueryType::INSERT !== $event->queryType && 0 === $event->affectedRows) {
			return;
		}

		$this->recording = true;
		try {
			$action = match ($event->queryType) {
				QueryType::INSERT => 'created',
				QueryType::UPDATE => 'updated',
				QueryType::DELETE => 'deleted',
			};

			$sanitizedValues = null !== $event->values ? $this->sanitizeValues($event->values, $event->table) : null;
			$summary = $event->summary ?? $this->defaultSummary($event);

			$objectId = null;
			$details = [
				'source' => 'query_builder',
				'table' => $event->table->name,
				'owner' => $event->table->owner,
				'affected_rows' => $event->affectedRows,
			];

			if (null !== $event->recordId) {
				$rawId = (string) $event->recordId;
				if (ctype_digit($rawId) && '0' !== $rawId) {
					$objectId = $event->recordId;
				} else {
					$details['record_key'] = $rawId;
				}
			}

			if ($this->auditContext->isOpen()) {
				// Buffers as a sub-event of the open request/command without flushing ORM state.
				$this->auditRecorder->record(
					$summary,
					$action,
					$event->table->auditObjectType,
					$objectId,
					null,
					$sanitizedValues,
					$details,
				);

				return;
			}

			// Outside an open AuditContext, write directly via DBAL so we never trigger
			// an unexpected $entityManager->flush() on unrelated dirty ORM entities.
			try {
				$auditTable = $this->tableNames->resolve('audit_log_entries');
				$siteId = SiteRegistry::hasCurrent() ? (int) (SiteRegistry::getCurrent()->getId() ?? 0) : 0;
				$this->connection->insert($auditTable, [
					'actor_type' => 'system',
					'action' => $action,
					'object_type' => $event->table->auditObjectType,
					'object_id' => $objectId,
					'site_id' => $siteId,
					'before_state' => null,
					'after_state' => null !== $sanitizedValues ? json_encode($sanitizedValues, JSON_THROW_ON_ERROR) : null,
					'context' => json_encode(['environment' => $this->environment, 'summary' => $summary, 'details' => $details], JSON_THROW_ON_ERROR),
					'summary' => $summary,
					'created_at' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s'),
				]);
			} catch (\Throwable) {
				// Direct DBAL audit failure must not abort the caller's completed write.
			}
		} finally {
			$this->recording = false;
		}
	}

	public static function blockQueryGenerationCacheKey(string $tableName): string
	{
		return 'iikiti_table_query_gen_'.$tableName;
	}

	private function bumpBlockQueryGeneration(string $tableName): void
	{
		if (null === $this->databaseCache) {
			return;
		}
		try {
			$key = self::blockQueryGenerationCacheKey($tableName);
			$item = $this->databaseCache->getItem($key);
			$current = $item->isHit() && is_int($item->get()) ? $item->get() : 1;
			$item->set($current + 1);
			$this->databaseCache->save($item);
		} catch (\Throwable) {
			// Cache invalidation failure must not break database writes.
		}
	}

	/**
	 * @param array<string, mixed> $values
	 *
	 * @return array<string, mixed>
	 */
	private function sanitizeValues(array $values, TableDefinition $table): array
	{
		$out = [];
		foreach ($values as $column => $value) {
			$dot = strrpos($column, '.');
			$unqualified = false !== $dot ? substr($column, $dot + 1) : $column;
			if ($table->isColumnSensitive($unqualified) || SiteTransferCatalog::isSensitiveName($unqualified)) {
				$out[$column] = '[REDACTED]';
				continue;
			}
			$out[$column] = self::capValue($value);
		}

		return $out;
	}

	private static function capValue(mixed $value): mixed
	{
		if ($value instanceof \DateTimeInterface) {
			return $value->format(DATE_ATOM);
		}
		if ($value instanceof \BackedEnum) {
			return $value->value;
		}
		if (is_string($value) && strlen($value) > self::MAX_VALUE_LENGTH) {
			return substr($value, 0, self::MAX_VALUE_LENGTH).'...[truncated]';
		}
		if (is_array($value)) {
			$redacted = [];
			foreach ($value as $k => $v) {
				$redacted[$k] = is_string($k) && SiteTransferCatalog::isSensitiveName($k) ? '[REDACTED]' : self::capValue($v);
			}
			$encoded = json_encode($redacted);
			if (false !== $encoded && strlen($encoded) > self::MAX_VALUE_LENGTH) {
				return '[truncated array]';
			}

			return $redacted;
		}

		return $value;
	}

	private function defaultSummary(QueryMutationEvent $event): string
	{
		return match ($event->queryType) {
			QueryType::INSERT => sprintf('Inserted row into %s', $event->table->name),
			QueryType::UPDATE => sprintf('Updated %d row(s) in %s', $event->affectedRows, $event->table->name),
			QueryType::DELETE => sprintf('Deleted %d row(s) from %s', $event->affectedRows, $event->table->name),
			QueryType::SELECT => sprintf('Queried %s', $event->table->name),
		};
	}
}
