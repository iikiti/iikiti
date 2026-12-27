<?php

declare(strict_types=1);

namespace iikiti\Extension\Sync\Service;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;

/**
 * Manages short-TTL remote peer leases with bounded renewals and monotonic
 * fencing tokens (`editor_locks` pattern) so stale coordinators are rejected.
 */
final class SyncLeaseManager
{
	public const DEFAULT_TTL_SECONDS = 120;
	public const MAX_RENEWALS = 10;

	public function __construct(
		private readonly Connection $connection,
		private readonly DatabaseTableNameResolver $tableNames,
	) {
	}

	/** @return array{fencingToken: int, expiresAt: string, renewals: int}|null */
	public function acquire(string $peerInstanceId, int $ttlSeconds = self::DEFAULT_TTL_SECONDS): ?array
	{
		$ttl = max(10, min(self::DEFAULT_TTL_SECONDS, $ttlSeconds));
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$expiresAt = $now->modify(sprintf('+%d seconds', $ttl));

		$row = $this->connection->fetchAssociative(
			sprintf(
				'INSERT INTO %s (peer_instance_id, renewals, expires_at, updated_at)
				 VALUES (:peer, 0, :expires, :now)
				 ON CONFLICT (peer_instance_id) DO UPDATE SET
				   fencing_token = nextval(pg_get_serial_sequence(%s, \'fencing_token\')),
				   renewals = 0,
				   expires_at = EXCLUDED.expires_at,
				   updated_at = EXCLUDED.updated_at
				 WHERE %s.expires_at <= :now
				 RETURNING fencing_token, expires_at, renewals',
				$this->tableNames->resolve('sync_leases'),
				$this->connection->quote($this->tableNames->resolve('sync_leases')),
				$this->tableNames->resolve('sync_leases'),
			),
			[
				'peer' => $peerInstanceId,
				'expires' => $expiresAt->format(\DateTimeInterface::ATOM),
				'now' => $now->format(\DateTimeInterface::ATOM),
			],
		);

		if (!is_array($row)) {
			return null;
		}

		return [
			'fencingToken' => (int) $row['fencing_token'],
			'expiresAt' => (string) $row['expires_at'],
			'renewals' => (int) $row['renewals'],
		];
	}

	public function renew(string $peerInstanceId, int $fencingToken, int $ttlSeconds = self::DEFAULT_TTL_SECONDS): bool
	{
		$ttl = max(10, min(self::DEFAULT_TTL_SECONDS, $ttlSeconds));
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$expiresAt = $now->modify(sprintf('+%d seconds', $ttl));

		$affected = $this->connection->executeStatement(
			sprintf(
				'UPDATE %s
				 SET renewals = renewals + 1, expires_at = :expires, updated_at = :now
				 WHERE peer_instance_id = :peer AND fencing_token = :token AND expires_at > :now AND renewals < :maxRenewals',
				$this->tableNames->resolve('sync_leases'),
			),
			[
				'peer' => $peerInstanceId,
				'token' => $fencingToken,
				'expires' => $expiresAt->format(\DateTimeInterface::ATOM),
				'now' => $now->format(\DateTimeInterface::ATOM),
				'maxRenewals' => self::MAX_RENEWALS,
			],
		);

		return $affected > 0;
	}

	public function isValidFencingToken(string $peerInstanceId, int $fencingToken): bool
	{
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM);
		$found = $this->connection->fetchOne(
			sprintf(
				'SELECT 1 FROM %s WHERE peer_instance_id = :peer AND fencing_token = :token AND expires_at > :now',
				$this->tableNames->resolve('sync_leases'),
			),
			['peer' => $peerInstanceId, 'token' => $fencingToken, 'now' => $now],
		);

		return false !== $found;
	}

	public function release(string $peerInstanceId, int $fencingToken): void
	{
		$this->connection->executeStatement(
			'DELETE FROM '.$this->tableNames->resolve('sync_leases').' WHERE peer_instance_id = :peer AND fencing_token = :token',
			['peer' => $peerInstanceId, 'token' => $fencingToken],
		);
	}
}
