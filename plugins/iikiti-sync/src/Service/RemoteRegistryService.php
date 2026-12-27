<?php

declare(strict_types=1);

namespace iikiti\Extension\Sync\Service;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Url\UriHelper;
use iikiti\Extension\Sync\Crypto\SyncCredentialKeyring;

/**
 * Manages `sync_remotes` with `UriHelper` validation (HTTPS in prod, no embedded
 * credentials) and `SyncCredentialKeyring`-encrypted per-peer service credentials.
 */
final class RemoteRegistryService
{
	public function __construct(
		private readonly Connection $connection,
		private readonly DatabaseTableNameResolver $tableNames,
		private readonly SyncCredentialKeyring $keyring,
		private readonly ?AuditRecorder $auditRecorder = null,
		private readonly bool $allowInsecureHttp = false,
	) {
	}

	public function addRemote(string $label, string $instanceId, string $baseUrl, #[\SensitiveParameter] string $credential, string $actorId = 'system'): int
	{
		$cleanLabel = trim($label);
		if (!preg_match('/^[a-z0-9][a-z0-9_-]{1,62}$/', $cleanLabel)) {
			throw new \InvalidArgumentException('Remote label must match ^[a-z0-9][a-z0-9_-]{1,62}$.');
		}
		$allowedSchemes = $this->allowInsecureHttp ? ['https', 'http'] : ['https'];
		$normalizedUrl = UriHelper::parseAbsoluteAuthorityUrl($baseUrl, $allowedSchemes, allowCredentials: false, allowQuery: false, allowFragment: false);
		if (null === $normalizedUrl) {
			throw new \InvalidArgumentException('Remote base_url must be a valid HTTPS URL without credentials, query, or fragment.');
		}
		if ('' === trim($credential)) {
			throw new \InvalidArgumentException('Remote service credential cannot be empty.');
		}

		$wrapped = $this->keyring->wrap($credential, 'sync_remote:'.$cleanLabel);
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM);

		$id = $this->connection->fetchOne(
			sprintf(
				'INSERT INTO %s (label, instance_id, base_url, credential_ciphertext, credential_key_id, enabled, created_at, updated_at)
				 VALUES (:label, :instanceId, :baseUrl, :ciphertext, :keyId, TRUE, :now, :now)
				 RETURNING id',
				$this->tableNames->resolve('sync_remotes'),
			),
			[
				'label' => $cleanLabel,
				'instanceId' => trim($instanceId),
				'baseUrl' => rtrim($baseUrl, '/'),
				'ciphertext' => $wrapped['ciphertext'],
				'keyId' => $wrapped['keyId'],
				'now' => $now,
			],
		);

		$this->auditRecorder?->record(
			sprintf('Registered sync remote "%s" (%s).', $cleanLabel, rtrim($baseUrl, '/')),
			'sync_remote_change',
			'sync_remotes',
			(int) $id,
			null,
			['label' => $cleanLabel, 'base_url' => rtrim($baseUrl, '/')],
			[],
			null,
			'system' === $actorId ? 'system' : 'user',
		);

		return (int) $id;
	}

	/** @return list<array<string, mixed>> */
	public function listRemotes(): array
	{
		return $this->connection->fetchAllAssociative(
			'SELECT id, label, instance_id, base_url, enabled, created_at, updated_at FROM '.$this->tableNames->resolve('sync_remotes').' ORDER BY label ASC',
		);
	}

	public function removeRemote(string $label, string $actorId = 'system'): bool
	{
		$affected = $this->connection->executeStatement(
			'DELETE FROM '.$this->tableNames->resolve('sync_remotes').' WHERE label = :label',
			['label' => $label],
		);
		if ($affected > 0) {
			$this->auditRecorder?->record(
				sprintf('Removed sync remote "%s".', $label),
				'sync_remote_change',
				'sync_remotes',
				null,
				['label' => $label],
				null,
				[],
				null,
				'system' === $actorId ? 'system' : 'user',
			);
		}

		return $affected > 0;
	}
}
