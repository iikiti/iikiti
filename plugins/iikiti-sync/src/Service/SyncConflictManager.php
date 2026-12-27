<?php

declare(strict_types=1);

namespace iikiti\Extension\Sync\Service;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;

/**
 * Manages the coordinator-owned `sync_conflicts` quarantine queue.
 */
final class SyncConflictManager
{
	public function __construct(
		private readonly Connection $connection,
		private readonly DatabaseTableNameResolver $tableNames,
		private readonly ?AuditRecorder $auditRecorder = null,
	) {
	}

	/**
	 * @param array<string, mixed>|null $localSnapshot
	 * @param array<string, mixed>|null $remoteSnapshot
	 */
	public function quarantine(
		int $policyId,
		string $conflictKind,
		string $type,
		string $itemKey,
		string $siteKey,
		?string $baseHash,
		?string $localHash,
		?string $remoteHash,
		?array $localSnapshot = null,
		?array $remoteSnapshot = null,
	): int {
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM);
		$id = $this->connection->fetchOne(
			sprintf(
				'INSERT INTO %s (policy_id, conflict_kind, type, item_key, site_key, base_hash, local_hash, remote_hash, local_snapshot, remote_snapshot, status, created_at)
				 VALUES (:policyId, :kind, :type, :key, :siteKey, :baseHash, :localHash, :remoteHash, :localSnap, :remoteSnap, \'open\', :now)
				 RETURNING id',
				$this->tableNames->resolve('sync_conflicts'),
			),
			[
				'policyId' => $policyId,
				'kind' => $conflictKind,
				'type' => $type,
				'key' => $itemKey,
				'siteKey' => $siteKey,
				'baseHash' => $baseHash,
				'localHash' => $localHash,
				'remoteHash' => $remoteHash,
				'localSnap' => null !== $localSnapshot ? json_encode($localSnapshot, JSON_THROW_ON_ERROR) : null,
				'remoteSnap' => null !== $remoteSnapshot ? json_encode($remoteSnapshot, JSON_THROW_ON_ERROR) : null,
				'now' => $now,
			],
		);

		return (int) $id;
	}

	/** @return list<array<string, mixed>> */
	public function listOpen(?int $policyId = null): array
	{
		$sql = 'SELECT id, policy_id, conflict_kind, type, item_key, site_key, base_hash, local_hash, remote_hash, status, created_at FROM '.$this->tableNames->resolve('sync_conflicts').' WHERE status = \'open\'';
		$params = [];
		if (null !== $policyId) {
			$sql .= ' AND policy_id = :policyId';
			$params['policyId'] = $policyId;
		}
		$sql .= ' ORDER BY created_at ASC';

		return $this->connection->fetchAllAssociative($sql, $params);
	}

	public function markResolved(int $conflictId, string $winner, string $actorId = 'system'): void
	{
		if (!in_array($winner, ['local', 'remote'], true)) {
			throw new \InvalidArgumentException('Conflict winner must be "local" or "remote".');
		}
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM);
		$this->connection->executeStatement(
			'UPDATE '.$this->tableNames->resolve('sync_conflicts').' SET status = \'resolved\', resolved_winner = :winner, resolved_by = :by, resolved_at = :now WHERE id = :id',
			['id' => $conflictId, 'winner' => $winner, 'by' => $actorId, 'now' => $now],
		);

		$this->auditRecorder?->record(
			sprintf('Resolved sync conflict #%d with winner "%s".', $conflictId, $winner),
			'sync_conflict_resolve',
			'sync_conflicts',
			$conflictId,
			null,
			['winner' => $winner],
			[],
			null,
			'system' === $actorId ? 'system' : 'user',
		);
	}
}
