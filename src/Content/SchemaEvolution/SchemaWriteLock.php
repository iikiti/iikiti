<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\SchemaEvolution;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Coordinates PostgreSQL advisory locks and uncached durable-lock checks
 * against `content_type_schema_migrations` so entry writes and schema
 * migrations serialize cleanly with strict per-site tenant isolation.
 */
final class SchemaWriteLock implements ResetInterface
{
	/** @var array<int, true> */
	private array $heldSessionLocks = [];

	private bool $bypassForExecutor = false;

	public function __construct(
		private readonly Connection $connection,
		private readonly DatabaseTableNameResolver $tableNames,
	) {
	}

	public static function advisoryKeyForSiteSlug(int $siteId, string $slug): int
	{
		$hash = hash('sha256', sprintf('iikiti.ct_schema.%d.%s', max(0, $siteId), strtolower(trim($slug))), true);
		/** @var array{1: int} $unpacked */
		$unpacked = unpack('q', substr($hash, 0, 8));

		return $unpacked[1];
	}

	/**
	 * Runs a callback with the executor bypass flag enabled so the migration
	 * executor's own schema/property writes are not blocked by the write guard.
	 *
	 * @template T
	 *
	 * @param callable(): T $callback
	 *
	 * @return T
	 */
	public function runAsExecutor(callable $callback): mixed
	{
		$prev = $this->bypassForExecutor;
		$this->bypassForExecutor = true;
		try {
			return $callback();
		} finally {
			$this->bypassForExecutor = $prev;
		}
	}

	public function isExecutorBypassActive(): bool
	{
		return $this->bypassForExecutor;
	}

	public function acquireExclusiveXact(int $siteId, string $slug): void
	{
		if (!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
			return;
		}
		$this->connection->executeStatement(
			'SELECT pg_advisory_xact_lock(:key)',
			['key' => self::advisoryKeyForSiteSlug($siteId, $slug)],
		);
	}

	public function acquireSharedForCurrentScope(int $siteId, string $slug): void
	{
		if (!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
			return;
		}

		// Acquire both global (0) and site-scoped keys in deterministic order
		// so a global CT migration also serializes against site entries.
		$keys = [self::advisoryKeyForSiteSlug(0, $slug)];
		if ($siteId > 0) {
			$keys[] = self::advisoryKeyForSiteSlug($siteId, $slug);
		}
		sort($keys);

		if ($this->connection->isTransactionActive()) {
			foreach ($keys as $key) {
				$this->connection->executeStatement('SELECT pg_advisory_xact_lock_shared(:key)', ['key' => $key]);
			}

			return;
		}

		foreach ($keys as $key) {
			if (!isset($this->heldSessionLocks[$key])) {
				$this->connection->executeStatement('SELECT pg_advisory_lock_shared(:key)', ['key' => $key]);
				$this->heldSessionLocks[$key] = true;
			}
		}
	}

	public function assertWritable(int $siteId, string $slug): void
	{
		if ($this->bypassForExecutor || '' === $slug) {
			return;
		}

		$this->acquireSharedForCurrentScope($siteId, $slug);
		$activeRunId = $this->findActiveRunIdForSiteSlug($siteId, $slug);
		if (null !== $activeRunId) {
			$this->releaseSessionLocks();

			throw new ContentTypeSchemaLockedException($slug, $activeRunId);
		}
	}

	/**
	 * Finds an active migration run blocking entries on ($siteId, $slug) —
	 * matching either the exact site or a global (site_id = 0) content type.
	 */
	public function findActiveRunIdForSiteSlug(int $siteId, string $slug): ?int
	{
		try {
			$table = $this->tableNames->resolve('content_type_schema_migrations');
			$id = $this->connection->fetchOne(
				sprintf(
					"SELECT id FROM %s
					 WHERE content_type_slug = :slug
					   AND (site_id = :siteId OR site_id = 0)
					   AND status IN ('running', 'finalizing')
					 LIMIT 1",
					$table,
				),
				['slug' => $slug, 'siteId' => max(0, $siteId)],
			);

			return is_numeric($id) ? (int) $id : null;
		} catch (TableNotFoundException) {
			return null;
		}
	}

	/**
	 * Finds an active migration run for a specific ContentTypeDefinition ID.
	 */
	public function findActiveRunIdForContentType(int $contentTypeId): ?int
	{
		try {
			$table = $this->tableNames->resolve('content_type_schema_migrations');
			$id = $this->connection->fetchOne(
				sprintf(
					"SELECT id FROM %s
					 WHERE content_type_id = :ctId
					   AND status IN ('running', 'finalizing')
					 LIMIT 1",
					$table,
				),
				['ctId' => $contentTypeId],
			);

			return is_numeric($id) ? (int) $id : null;
		} catch (TableNotFoundException) {
			return null;
		}
	}

	public function releaseSessionLocks(): void
	{
		if ([] === $this->heldSessionLocks) {
			return;
		}
		$keys = array_keys($this->heldSessionLocks);
		$this->heldSessionLocks = [];

		if (!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
			return;
		}

		foreach ($keys as $key) {
			try {
				$this->connection->executeStatement('SELECT pg_advisory_unlock_shared(:key)', ['key' => $key]);
			} catch (\Throwable) {
				// Best-effort unlock; connection teardown also releases session advisory locks.
			}
		}
	}

	#[\Override]
	public function reset(): void
	{
		$this->bypassForExecutor = false;
		$this->releaseSessionLocks();
	}
}
