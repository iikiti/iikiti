<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\BlockEditor\Collaboration;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\User;

/**
 * Atomic PostgreSQL exclusive-lock manager for single-user block editor mode.
 *
 * Uses `INSERT ... ON CONFLICT (lock_key) DO UPDATE ... WHERE ... RETURNING *`
 * with a monotonic `fencing_token` so stale tabs or taken-over editors cannot
 * write after losing the lock.
 */
final readonly class EditorLockManager
{
	public const int DEFAULT_TTL_SECONDS = 45;

	public function __construct(
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
	) {
	}

	/**
	 * @param array{contextType:string, contextId:int, siteId:int, contentLocale:?string} $context
	 */
	public function acquireOrRenew(
		string $lockKey,
		array $context,
		User $user,
		string $displayName,
		string $tabId,
		int $ttlSeconds = self::DEFAULT_TTL_SECONDS,
		int $attempt = 0,
	): EditorLockResult {
		$table = $this->tableNames->resolve('editor_locks');
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$expiresAt = $now->modify(sprintf('+%d seconds', max(5, $ttlSeconds)));
		$userId = (int) ($user->getId() ?? 0);

		$sql = sprintf(
			'INSERT INTO %s ('.
			'lock_key, context_type, context_id, site_id, content_locale, '.
			'holder_user_id, holder_display_name, holder_tab_id, fencing_token, acquired_at, expires_at'.
			') VALUES ('.
			':lockKey, :contextType, :contextId, :siteId, :contentLocale, '.
			':userId, :displayName, :tabId, 1, :now, :expiresAt'.
			') '.
			'ON CONFLICT (lock_key) DO UPDATE SET '.
			'holder_user_id = EXCLUDED.holder_user_id, '.
			'holder_display_name = EXCLUDED.holder_display_name, '.
			'holder_tab_id = EXCLUDED.holder_tab_id, '.
			'fencing_token = CASE '.
			'WHEN %s.holder_user_id = EXCLUDED.holder_user_id '.
			'AND %s.holder_tab_id = EXCLUDED.holder_tab_id '.
			'AND %s.expires_at > :now '.
			'THEN %s.fencing_token '.
			'ELSE %s.fencing_token + 1 '.
			'END, '.
			'acquired_at = CASE '.
			'WHEN %s.holder_user_id = EXCLUDED.holder_user_id '.
			'AND %s.holder_tab_id = EXCLUDED.holder_tab_id '.
			'AND %s.expires_at > :now '.
			'THEN %s.acquired_at '.
			'ELSE EXCLUDED.acquired_at '.
			'END, '.
			'expires_at = EXCLUDED.expires_at '.
			'WHERE %s.expires_at <= :now '.
			'OR (%s.holder_user_id = EXCLUDED.holder_user_id AND %s.holder_tab_id = EXCLUDED.holder_tab_id) '.
			'RETURNING holder_user_id, holder_display_name, fencing_token, acquired_at, expires_at',
			$table,
			$table,
			$table,
			$table,
			$table,
			$table,
			$table,
			$table,
			$table,
			$table,
			$table,
			$table,
			$table,
		);

		$row = $this->connection->fetchAssociative($sql, [
			'lockKey' => $lockKey,
			'contextType' => $context['contextType'],
			'contextId' => $context['contextId'],
			'siteId' => $context['siteId'],
			'contentLocale' => $context['contentLocale'],
			'userId' => $userId,
			'displayName' => $displayName,
			'tabId' => $tabId,
			'now' => $now->format(\DateTimeInterface::ATOM),
			'expiresAt' => $expiresAt->format(\DateTimeInterface::ATOM),
		]);

		if (is_array($row)) {
			return new EditorLockResult(
				status: 'acquired',
				lockToken: (string) $row['fencing_token'],
				holder: $this->formatHolder($row),
			);
		}

		$existing = $this->connection->fetchAssociative(
			sprintf('SELECT holder_user_id, holder_display_name, fencing_token, acquired_at, expires_at FROM %s WHERE lock_key = :lockKey', $table),
			['lockKey' => $lockKey],
		);

		if (!is_array($existing)) {
			if ($attempt < 1) {
				return $this->acquireOrRenew($lockKey, $context, $user, $displayName, $tabId, $ttlSeconds, $attempt + 1);
			}

			return new EditorLockResult(status: 'contested', lockToken: null, holder: null);
		}

		$status = (int) $existing['holder_user_id'] === $userId ?
			'locked_by_self_other_tab' :
			'locked_by_other';

		return new EditorLockResult(
			status: $status,
			lockToken: null,
			holder: $this->formatHolder($existing),
		);
	}

	/**
	 * Atomically transfers an exclusive lock to `$user`/`$tabId`.
	 * When `$expectedHolderUserId` is set (self-takeover without force-takeover
	 * privilege), the `ON CONFLICT DO UPDATE` is guarded so it cannot race and
	 * steal a lock acquired by another user in the meantime.
	 *
	 * @param array{contextType:string, contextId:int, siteId:int, contentLocale:?string} $context
	 */
	public function takeover(
		string $lockKey,
		array $context,
		User $user,
		string $displayName,
		string $tabId,
		int $ttlSeconds = self::DEFAULT_TTL_SECONDS,
		?int $expectedHolderUserId = null,
	): EditorLockResult {
		$table = $this->tableNames->resolve('editor_locks');
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$expiresAt = $now->modify(sprintf('+%d seconds', max(5, $ttlSeconds)));
		$userId = (int) ($user->getId() ?? 0);

		$previousRow = $this->connection->fetchAssociative(
			sprintf('SELECT holder_user_id, holder_display_name, holder_tab_id FROM %s WHERE lock_key = :lockKey', $table),
			['lockKey' => $lockKey],
		);
		$previousHolder = is_array($previousRow) ? [
			'userId' => (int) $previousRow['holder_user_id'],
			'displayName' => (string) $previousRow['holder_display_name'],
			'tabId' => (string) $previousRow['holder_tab_id'],
		] : null;

		$whereClause = null !== $expectedHolderUserId ?
			sprintf('WHERE %s.holder_user_id = :expectedHolderUserId OR %s.expires_at <= :now ', $table, $table) :
			'';

		$sql = sprintf(
			'INSERT INTO %s ('.
			'lock_key, context_type, context_id, site_id, content_locale, '.
			'holder_user_id, holder_display_name, holder_tab_id, fencing_token, acquired_at, expires_at'.
			') VALUES ('.
			':lockKey, :contextType, :contextId, :siteId, :contentLocale, '.
			':userId, :displayName, :tabId, 1, :now, :expiresAt'.
			') '.
			'ON CONFLICT (lock_key) DO UPDATE SET '.
			'holder_user_id = EXCLUDED.holder_user_id, '.
			'holder_display_name = EXCLUDED.holder_display_name, '.
			'holder_tab_id = EXCLUDED.holder_tab_id, '.
			'fencing_token = %s.fencing_token + 1, '.
			'acquired_at = EXCLUDED.acquired_at, '.
			'expires_at = EXCLUDED.expires_at '.
			'%s'.
			'RETURNING holder_user_id, holder_display_name, fencing_token, acquired_at, expires_at',
			$table,
			$table,
			$whereClause,
		);

		$params = [
			'lockKey' => $lockKey,
			'contextType' => $context['contextType'],
			'contextId' => $context['contextId'],
			'siteId' => $context['siteId'],
			'contentLocale' => $context['contentLocale'],
			'userId' => $userId,
			'displayName' => $displayName,
			'tabId' => $tabId,
			'now' => $now->format(\DateTimeInterface::ATOM),
			'expiresAt' => $expiresAt->format(\DateTimeInterface::ATOM),
		];
		if (null !== $expectedHolderUserId) {
			$params['expectedHolderUserId'] = $expectedHolderUserId;
		}

		$row = $this->connection->fetchAssociative($sql, $params);
		if (!is_array($row)) {
			if (null !== $expectedHolderUserId) {
				return new EditorLockResult(
					status: 'contested',
					lockToken: null,
					holder: $this->currentHolder($lockKey),
					previousHolder: $previousHolder,
				);
			}

			throw new \RuntimeException(sprintf('Exclusive lock takeover failed unexpectedly for key "%s".', $lockKey));
		}

		return new EditorLockResult(
			status: 'acquired',
			lockToken: (string) $row['fencing_token'],
			holder: $this->formatHolder($row),
			previousHolder: $previousHolder,
		);
	}

	public function release(string $lockKey, int $userId, string $tabId): bool
	{
		$table = $this->tableNames->resolve('editor_locks');
		$deleted = $this->connection->executeStatement(
			sprintf('DELETE FROM %s WHERE lock_key = :lockKey AND holder_user_id = :userId AND holder_tab_id = :tabId', $table),
			[
				'lockKey' => $lockKey,
				'userId' => $userId,
				'tabId' => $tabId,
			],
		);

		return $deleted > 0;
	}

	/**
	 * Validates that the caller holds a non-expired exclusive lock matching both
	 * `tabId` and `lockToken` (fencing token).
	 */
	public function validateWriteAccess(
		string $lockKey,
		int $userId,
		string $tabId,
		string $lockToken,
	): EditorLockValidation {
		$table = $this->tableNames->resolve('editor_locks');
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

		$row = $this->connection->fetchAssociative(
			sprintf('SELECT holder_user_id, holder_display_name, holder_tab_id, fencing_token, acquired_at, expires_at FROM %s WHERE lock_key = :lockKey', $table),
			['lockKey' => $lockKey],
		);

		if (!is_array($row)) {
			return new EditorLockValidation(allowed: false, holder: null);
		}

		$expiresAt = new \DateTimeImmutable((string) $row['expires_at']);
		$holder = $this->formatHolder($row);

		if ($expiresAt <= $now) {
			return new EditorLockValidation(allowed: false, holder: null);
		}

		if (
			'' === trim($tabId) ||
			'' === trim($lockToken) ||
			(int) $row['holder_user_id'] !== $userId ||
			(string) $row['holder_tab_id'] !== $tabId ||
			!hash_equals((string) $row['fencing_token'], $lockToken)
		) {
			return new EditorLockValidation(allowed: false, holder: $holder);
		}

		return new EditorLockValidation(allowed: true, holder: $holder);
	}

	/**
	 * Returns an active lock held by another user/tab across any locale for the
	 * given target, or `null` if no conflicting lock exists.
	 *
	 * @return array{userId:int, displayName:string, acquiredAt:string, expiresAt:string}|null
	 */
	public function findActiveLockByOtherForTarget(
		int $siteId,
		string $contextType,
		int $contextId,
		int $userId,
		string $tabId = '',
	): ?array {
		$table = $this->tableNames->resolve('editor_locks');
		$normalizedType = 'page' === $contextType ? 'object' : $contextType;
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

		$row = $this->connection->fetchAssociative(
			sprintf(
				'SELECT holder_user_id, holder_display_name, acquired_at, expires_at FROM %s '.
				'WHERE site_id = :siteId AND context_type = :contextType AND context_id = :contextId '.
				'AND expires_at > :now AND NOT (holder_user_id = :userId AND holder_tab_id = :tabId) '.
				'ORDER BY expires_at DESC LIMIT 1',
				$table,
			),
			[
				'siteId' => max(0, $siteId),
				'contextType' => $normalizedType,
				'contextId' => $contextId,
				'now' => $now->format(\DateTimeInterface::ATOM),
				'userId' => $userId,
				'tabId' => $tabId,
			],
		);

		return is_array($row) ? $this->formatHolder($row) : null;
	}

	/**
	 * Read-only query returning all active (non-expired) exclusive editor locks
	 * for the given target across all locales, performing zero writes or cleanup.
	 *
	 * @return list<array{lockKey: string, contentLocale: ?string, userId: int, displayName: string, acquiredAt: string, expiresAt: string}>
	 */
	public function findActiveLocksForTarget(int $siteId, string $contextType, int $contextId): array
	{
		$table = $this->tableNames->resolve('editor_locks');
		$normalizedType = 'page' === $contextType ? 'object' : $contextType;
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

		/** @var list<array<string, mixed>> $rows */
		$rows = $this->connection->fetchAllAssociative(
			sprintf(
				'SELECT lock_key, content_locale, holder_user_id, holder_display_name, acquired_at, expires_at FROM %s '.
				'WHERE site_id = :siteId AND context_type = :contextType AND context_id = :contextId '.
				'AND expires_at > :now ORDER BY expires_at DESC',
				$table,
			),
			[
				'siteId' => max(0, $siteId),
				'contextType' => $normalizedType,
				'contextId' => $contextId,
				'now' => $now->format(\DateTimeInterface::ATOM),
			],
		);

		$locks = [];
		foreach ($rows as $row) {
			$locks[] = [
				'lockKey' => (string) $row['lock_key'],
				'contentLocale' => null !== $row['content_locale'] ? (string) $row['content_locale'] : null,
				'userId' => (int) $row['holder_user_id'],
				'displayName' => (string) $row['holder_display_name'],
				'acquiredAt' => (string) $row['acquired_at'],
				'expiresAt' => (string) $row['expires_at'],
			];
		}

		return $locks;
	}

	/**
	 * @return array{userId:int, displayName:string, acquiredAt:string, expiresAt:string}|null
	 */
	public function currentHolder(string $lockKey): ?array
	{
		$table = $this->tableNames->resolve('editor_locks');
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$row = $this->connection->fetchAssociative(
			sprintf('SELECT holder_user_id, holder_display_name, acquired_at, expires_at FROM %s WHERE lock_key = :lockKey AND expires_at > :now', $table),
			[
				'lockKey' => $lockKey,
				'now' => $now->format(\DateTimeInterface::ATOM),
			],
		);

		return is_array($row) ? $this->formatHolder($row) : null;
	}

	/**
	 * @param array<string, mixed> $row
	 *
	 * @return array{userId:int, displayName:string, acquiredAt:string, expiresAt:string}
	 */
	private function formatHolder(array $row): array
	{
		return [
			'userId' => (int) $row['holder_user_id'],
			'displayName' => (string) $row['holder_display_name'],
			'acquiredAt' => (string) $row['acquired_at'],
			'expiresAt' => (string) $row['expires_at'],
		];
	}
}
