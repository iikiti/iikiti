<?php

declare(strict_types=1);

namespace iikiti\CMS\ControlPlane\Plugin;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use Symfony\Component\Uid\Uuid;

/**
 * Manages desired per-site plugin policies on the Control Plane and enqueues
 * signed `reconcile_plugins` commands for active Remote Site Runtimes.
 */
final readonly class ControlPlanePluginPolicyService
{
	/** @var list<string> */
	private const array ALLOWED_STATES = ['enabled', 'disabled', 'removed'];

	public function __construct(
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
		private AuditRecorder $auditRecorder,
	) {
	}

	/**
	 * @param list<array{pluginSlug: string, desiredState: string, pinnedVersion?: string|null, configOverride?: array<string, mixed>|null}> $policies
	 */
	public function setSitePolicies(int $siteId, array $policies): int
	{
		$policyTable = $this->tableNames->resolve('cp_site_plugin_policies');
		$runtimesTable = $this->tableNames->resolve('cp_site_runtimes');
		$commandsTable = $this->tableNames->resolve('cp_runtime_commands');
		$nowSql = new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->format('Y-m-d H:i:sP');

		$normalized = [];
		foreach ($policies as $policy) {
			$slug = trim($policy['pluginSlug']);
			$state = strtolower(trim($policy['desiredState']));
			if ('' === $slug || !in_array($state, self::ALLOWED_STATES, true)) {
				throw new \InvalidArgumentException(sprintf('Invalid plugin policy for "%s" (state "%s").', $slug, $state));
			}
			$normalized[] = [
				'pluginSlug' => $slug,
				'desiredState' => $state,
				'pinnedVersion' => isset($policy['pinnedVersion']) && '' !== trim($policy['pinnedVersion']) ? trim($policy['pinnedVersion']) : null,
				'configOverride' => $policy['configOverride'] ?? null,
			];
		}

		$dispatched = $this->connection->transactional(function () use ($policyTable, $runtimesTable, $commandsTable, $siteId, $normalized, $nowSql): int {
			foreach ($normalized as $entry) {
				$overrideJson = null !== $entry['configOverride'] ? json_encode($entry['configOverride'], JSON_THROW_ON_ERROR) : null;
				$this->connection->executeStatement(
					sprintf(
						<<<'SQL'
							INSERT INTO %s (site_id, plugin_slug, desired_state, pinned_version, config_override_json, updated_at)
							VALUES (:siteId, :slug, :state, :version, :override, :updatedAt)
							ON CONFLICT (site_id, plugin_slug) DO UPDATE SET
								desired_state = EXCLUDED.desired_state,
								pinned_version = EXCLUDED.pinned_version,
								config_override_json = EXCLUDED.config_override_json,
								updated_at = EXCLUDED.updated_at
							SQL,
						$policyTable,
					),
					[
						'siteId' => $siteId,
						'slug' => $entry['pluginSlug'],
						'state' => $entry['desiredState'],
						'version' => $entry['pinnedVersion'],
						'override' => $overrideJson,
						'updatedAt' => $nowSql,
					],
				);
			}

			$runtimes = $this->connection->fetchAllAssociative(
				sprintf("SELECT id FROM %s WHERE site_id = :siteId AND status = 'active'", $runtimesTable),
				['siteId' => $siteId],
			);
			foreach ($runtimes as $runtime) {
				$this->connection->insert($commandsTable, [
					'id' => Uuid::v7()->toRfc4122(),
					'runtime_id' => (int) $runtime['id'],
					'command_type' => 'reconcile_plugins',
					'payload_json' => json_encode(['policies' => $normalized], JSON_THROW_ON_ERROR),
					'status' => 'pending',
					'attempt_count' => 0,
					'created_at' => $nowSql,
				]);
			}

			return count($runtimes);
		});

		$this->auditRecorder->record(
			summary: sprintf('Updated %d Control Plane plugin policies for site #%d (%d runtimes queued).', count($normalized), $siteId, $dispatched),
			action: 'runtime_plugins_reconciled',
			objectType: 'site',
			objectId: $siteId,
			details: ['policy_count' => count($normalized), 'runtimes_queued' => $dispatched],
			siteId: $siteId,
		);

		return $dispatched;
	}
}
