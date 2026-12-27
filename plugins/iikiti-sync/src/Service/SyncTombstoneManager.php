<?php

declare(strict_types=1);

namespace iikiti\Extension\Sync\Service;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;

/**
 * Tracks soft-delete tombstones (90-day default retention) and enforces the
 * resurrection guard so deleted items are not silently recreated by peers.
 */
final class SyncTombstoneManager
{
	public const DEFAULT_RETENTION_DAYS = 90;

	public function __construct(
		private readonly Connection $connection,
		private readonly DatabaseTableNameResolver $tableNames,
	) {
	}

	public function recordDeletion(
		string $type,
		string $itemUuid,
		string $siteKey,
		string $deletedByInstanceId,
		string $payloadHash,
		int $retentionDays = self::DEFAULT_RETENTION_DAYS,
	): void {
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$expiresAt = $now->modify(sprintf('+%d days', max(1, $retentionDays)));

		$this->connection->executeStatement(
			sprintf(
				'INSERT INTO %s (item_uuid, type, site_key, deleted_by_instance_id, payload_hash, deleted_at, expires_at)
				 VALUES (:uuid, :type, :siteKey, :instanceId, :hash, :now, :expires)
				 ON CONFLICT (type, item_uuid) DO UPDATE SET
				   payload_hash = EXCLUDED.payload_hash,
				   deleted_by_instance_id = EXCLUDED.deleted_by_instance_id,
				   deleted_at = EXCLUDED.deleted_at,
				   expires_at = EXCLUDED.expires_at',
				$this->tableNames->resolve('sync_tombstones'),
			),
			[
				'uuid' => strtolower($itemUuid),
				'type' => $type,
				'siteKey' => $siteKey,
				'instanceId' => $deletedByInstanceId,
				'hash' => $payloadHash,
				'now' => $now->format(\DateTimeInterface::ATOM),
				'expires' => $expiresAt->format(\DateTimeInterface::ATOM),
			],
		);
	}

	/**
	 * Checks whether an incoming create/update hits a local tombstone.
	 *
	 * @return 'none'|'skip_deleted'|'conflict'
	 */
	public function checkResurrection(string $type, string $itemUuid, string $incomingHash): string
	{
		$tombstoneHash = $this->connection->fetchOne(
			'SELECT payload_hash FROM '.$this->tableNames->resolve('sync_tombstones').' WHERE type = :type AND item_uuid = :uuid',
			['type' => $type, 'uuid' => strtolower($itemUuid)],
		);
		if (!is_string($tombstoneHash)) {
			return 'none';
		}

		// Same payload hash as deleted version => skip ("deleted here, not propagated").
		// Different payload hash => peer modified it after deletion => delete_modify conflict.
		return hash_equals(trim($tombstoneHash), trim($incomingHash)) ? 'skip_deleted' : 'conflict';
	}

	/**
	 * Clears a tombstone **only** on intentional local re-creation or explicit
	 * conflict resolution (never on ordinary incoming sync items).
	 */
	public function clearOnLocalRecreate(string $type, string $itemUuid): void
	{
		$this->connection->executeStatement(
			'DELETE FROM '.$this->tableNames->resolve('sync_tombstones').' WHERE type = :type AND item_uuid = :uuid',
			['type' => $type, 'uuid' => strtolower($itemUuid)],
		);
	}

	public function pruneExpired(): int
	{
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM);

		return $this->connection->executeStatement(
			'DELETE FROM '.$this->tableNames->resolve('sync_tombstones').' WHERE expires_at <= :now',
			['now' => $now],
		);
	}

	public function isPolicyStale(?\DateTimeImmutable $lastSyncedAt, int $retentionDays = self::DEFAULT_RETENTION_DAYS): bool
	{
		if (null === $lastSyncedAt) {
			return false;
		}
		$cutoff = new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->modify(sprintf('-%d days', $retentionDays));

		return $lastSyncedAt < $cutoff;
	}
}
