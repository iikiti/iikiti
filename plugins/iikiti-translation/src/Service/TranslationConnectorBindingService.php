<?php

declare(strict_types=1);

namespace iikiti\Extension\Translation\Service;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;

/**
 * Manages site-scoped TMS/MT connector bindings and external sync ledger rows.
 */
final readonly class TranslationConnectorBindingService
{
	public function __construct(
		private Connection $connection,
		private DatabaseTableNameResolver $tableResolver,
		private ?AuditRecorder $auditRecorder = null,
	) {
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public function getBinding(int $siteId, string $connectorKey): ?array
	{
		$table = $this->tableResolver->resolve('translation_connector_bindings');
		$row = $this->connection->fetchAssociative(
			sprintf(
				'SELECT id, site_id, connector_key, connected_account_id, enabled, config_json, webhook_secret_ref, last_synced_at, last_error, updated_at '.
				'FROM %s WHERE site_id = :siteId AND connector_key = :key',
				$table,
			),
			['siteId' => $siteId, 'key' => $connectorKey],
		);
		if (false === $row) {
			return null;
		}

		$decodedRaw = is_string($row['config_json'] ?? null) ?
			json_decode($row['config_json'], true) :
			($row['config_json'] ?? null);
		$decodedConfig = is_array($decodedRaw) ? $decodedRaw : [];

		return [
			'id' => (int) $row['id'],
			'siteId' => (int) $row['site_id'],
			'connectorKey' => (string) $row['connector_key'],
			'connectedAccountId' => (int) $row['connected_account_id'],
			'enabled' => (bool) $row['enabled'],
			'config' => $decodedConfig,
			'webhookSecretRef' => is_string($row['webhook_secret_ref'] ?? null) ? $row['webhook_secret_ref'] : null,
			'lastSyncedAt' => is_string($row['last_synced_at'] ?? null) ? $row['last_synced_at'] : null,
			'lastError' => is_string($row['last_error'] ?? null) ? $row['last_error'] : null,
			'updatedAt' => (string) $row['updated_at'],
		];
	}

	/**
	 * @param array<string, mixed> $config
	 */
	public function upsertBinding(
		int $siteId,
		string $connectorKey,
		int $connectedAccountId,
		bool $enabled,
		array $config = [],
		?string $webhookSecretRef = null,
	): void {
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM);
		$configJson = json_encode($config, JSON_THROW_ON_ERROR);
		$table = $this->tableResolver->resolve('translation_connector_bindings');

		$this->connection->executeStatement(
			sprintf(
				'INSERT INTO %s (site_id, connector_key, connected_account_id, enabled, config_json, webhook_secret_ref, updated_at) '.
				'VALUES (:siteId, :key, :accountId, :enabled, :configJson, :secretRef, :now) '.
				'ON CONFLICT (site_id, connector_key) DO UPDATE SET '.
				'connected_account_id = EXCLUDED.connected_account_id, enabled = EXCLUDED.enabled, '.
				'config_json = EXCLUDED.config_json, '.
				'webhook_secret_ref = COALESCE(EXCLUDED.webhook_secret_ref, %s.webhook_secret_ref), '.
				'updated_at = EXCLUDED.updated_at',
				$table,
				$table,
			),
			[
				'siteId' => $siteId,
				'key' => $connectorKey,
				'accountId' => $connectedAccountId,
				'enabled' => $enabled,
				'configJson' => $configJson,
				'secretRef' => $webhookSecretRef,
				'now' => $now,
			],
		);

		$this->auditRecorder?->record(
			summary: sprintf('Updated translation connector binding "%s" for site #%d.', $connectorKey, $siteId),
			action: 'translation_connector_sync',
			objectType: 'translation_connector_binding',
			siteId: $siteId,
			details: ['connectorKey' => $connectorKey, 'enabled' => $enabled],
		);
	}

	public function deleteBinding(int $siteId, string $connectorKey): bool
	{
		$table = $this->tableResolver->resolve('translation_connector_bindings');

		return $this->connection->executeStatement(
			sprintf('DELETE FROM %s WHERE site_id = :siteId AND connector_key = :key', $table),
			['siteId' => $siteId, 'key' => $connectorKey],
		) > 0;
	}

	public function recordExternalSync(
		int $siteId,
		string $connectorKey,
		?int $translationJobId,
		string $objectType,
		int $objectId,
		string $sourceLocale,
		string $targetLocale,
		string $externalRef,
		string $sourceHash,
		string $state = 'pushed',
		?string $lastError = null,
	): int {
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM);
		$table = $this->tableResolver->resolve('translation_external_syncs');

		return (int) $this->connection->fetchOne(
			sprintf(
				'INSERT INTO %s (site_id, connector_key, translation_job_id, object_type, object_id, '.
				'source_locale, target_locale, external_ref, source_hash, state, last_error, created_at, updated_at) '.
				'VALUES (:siteId, :key, :jobId, :type, :objId, :src, :trg, :extRef, :hash, :state, :err, :now, :now) '.
				'ON CONFLICT (site_id, connector_key, external_ref) DO UPDATE SET '.
				'state = EXCLUDED.state, last_error = EXCLUDED.last_error, updated_at = EXCLUDED.updated_at '.
				'RETURNING id',
				$table,
			),
			[
				'siteId' => $siteId,
				'key' => $connectorKey,
				'jobId' => $translationJobId,
				'type' => $objectType,
				'objId' => $objectId,
				'src' => $sourceLocale,
				'trg' => $targetLocale,
				'extRef' => $externalRef,
				'hash' => $sourceHash,
				'state' => $state,
				'err' => $lastError,
				'now' => $now,
			],
		);
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	public function findOpenSyncs(string $connectorKey, ?int $siteId = null, int $limit = 50): array
	{
		$where = ['connector_key = :key', "state IN ('pushed', 'in_progress')"];
		$params = ['key' => $connectorKey, 'lim' => max(1, min(200, $limit))];
		$types = ['key' => ParameterType::STRING, 'lim' => ParameterType::INTEGER];

		if (null !== $siteId && $siteId > 0) {
			$where[] = 'site_id = :siteId';
			$params['siteId'] = $siteId;
			$types['siteId'] = ParameterType::INTEGER;
		}

		$table = $this->tableResolver->resolve('translation_external_syncs');

		return $this->connection->fetchAllAssociative(
			sprintf(
				'SELECT id, site_id, connector_key, translation_job_id, object_type, object_id, source_locale, target_locale, external_ref, source_hash, state '.
				'FROM %s WHERE %s ORDER BY updated_at ASC LIMIT :lim',
				$table,
				implode(' AND ', $where),
			),
			$params,
			$types,
		);
	}

	public function updateSyncState(int $syncId, int $siteId, string $state, ?string $error = null): void
	{
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM);
		$table = $this->tableResolver->resolve('translation_external_syncs');
		$this->connection->executeStatement(
			sprintf('UPDATE %s SET state = :state, last_error = :err, updated_at = :now WHERE id = :id AND site_id = :siteId', $table),
			['state' => $state, 'err' => $error, 'now' => $now, 'id' => $syncId, 'siteId' => $siteId],
		);
	}
}
