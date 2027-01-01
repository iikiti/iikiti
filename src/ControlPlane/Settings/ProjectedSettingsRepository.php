<?php

declare(strict_types=1);

namespace iikiti\CMS\ControlPlane\Settings;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Service\DatabaseCacheManager;

/**
 * Local read-only settings projection store on a Remote Site Runtime
 * (`runtime_projected_settings`, keyed by `namespace`, independent of local
 * `Application::$id`).
 */
final readonly class ProjectedSettingsRepository
{
	public function __construct(
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
		private ?DatabaseCacheManager $cacheManager = null,
	) {
	}

	/**
	 * @return array{namespace: string, payload: array<string, mixed>, sealedSecrets: array<string, string>, projectionVersion: int, sourceEtag: string}|null
	 */
	public function findByNamespace(string $namespace): ?array
	{
		$table = $this->tableNames->resolve('runtime_projected_settings');
		$row = $this->connection->fetchAssociative(
			sprintf('SELECT namespace, payload_json, sealed_secrets_json, projection_version, source_etag FROM %s WHERE namespace = :ns', $table),
			['ns' => $namespace],
		);
		if (!is_array($row)) {
			return null;
		}

		$payload = json_decode((string) ($row['payload_json'] ?? '{}'), true);
		$sealedSecrets = json_decode((string) ($row['sealed_secrets_json'] ?? '{}'), true);

		return [
			'namespace' => (string) $row['namespace'],
			'payload' => is_array($payload) ? $payload : [],
			'sealedSecrets' => is_array($sealedSecrets) ? $sealedSecrets : [],
			'projectionVersion' => (int) $row['projection_version'],
			'sourceEtag' => (string) $row['source_etag'],
		];
	}

	/**
	 * Atomically replaces projected namespaces if and only if `$projectionVersion`
	 * is strictly greater than `runtime_control_plane_link.last_settings_version`
	 * (serialized via `FOR UPDATE` row lock) and prunes any namespaces no longer
	 * present in the full projection.
	 *
	 * @param array<string, array{payload: array<string, mixed>, sealedSecrets?: array<string, string>, etag: string}> $namespaces
	 */
	public function applyProjection(int $projectionVersion, array $namespaces): bool
	{
		$table = $this->tableNames->resolve('runtime_projected_settings');
		$linkTable = $this->tableNames->resolve('runtime_control_plane_link');
		$nowSql = new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->format('Y-m-d H:i:sP');

		$applied = $this->connection->transactional(function () use ($table, $linkTable, $projectionVersion, $namespaces, $nowSql): bool {
			$currentVersion = $this->connection->fetchOne(
				sprintf('SELECT last_settings_version FROM %s WHERE id = 1 FOR UPDATE', $linkTable),
			);
			$baselineVersion = false !== $currentVersion ? (int) $currentVersion : (int) $this->connection->fetchOne(
				sprintf('SELECT COALESCE(MAX(projection_version), 0) FROM %s', $table),
			);
			if ($projectionVersion <= $baselineVersion) {
				return false;
			}

			// Prune stale namespaces whose RuntimeVisibility was downgraded to None.
			$incomingNamespaces = array_keys($namespaces);
			if ([] === $incomingNamespaces) {
				$this->connection->executeStatement(sprintf('DELETE FROM %s', $table));
			} else {
				$placeholders = [];
				$params = [];
				foreach ($incomingNamespaces as $i => $ns) {
					$param = 'ns'.$i;
					$placeholders[] = ':'.$param;
					$params[$param] = $ns;
				}
				$this->connection->executeStatement(
					sprintf('DELETE FROM %s WHERE namespace NOT IN (%s)', $table, implode(', ', $placeholders)),
					$params,
				);
			}

			foreach ($namespaces as $namespace => $entry) {
				$payloadJson = json_encode($entry['payload'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
				$sealedJson = json_encode($entry['sealedSecrets'] ?? [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
				$this->connection->executeStatement(
					sprintf(
						<<<'SQL'
							INSERT INTO %s (namespace, payload_json, sealed_secrets_json, projection_version, source_etag, synced_at)
							VALUES (:ns, :payload, :sealed, :version, :etag, :syncedAt)
							ON CONFLICT (namespace) DO UPDATE SET
								payload_json = EXCLUDED.payload_json,
								sealed_secrets_json = EXCLUDED.sealed_secrets_json,
								projection_version = EXCLUDED.projection_version,
								source_etag = EXCLUDED.source_etag,
								synced_at = EXCLUDED.synced_at
							SQL,
						$table,
					),
					[
						'ns' => $namespace,
						'payload' => $payloadJson,
						'sealed' => $sealedJson,
						'version' => $projectionVersion,
						'etag' => $entry['etag'],
						'syncedAt' => $nowSql,
					],
				);
			}

			$this->connection->executeStatement(
				sprintf('UPDATE %s SET last_settings_version = :version WHERE id = 1', $linkTable),
				['version' => $projectionVersion],
			);

			return true;
		});

		if ($applied) {
			$this->cacheManager?->bumpGeneration('runtime_projected_settings');
		}

		return $applied;
	}
}
