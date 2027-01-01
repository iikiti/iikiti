<?php

declare(strict_types=1);

namespace iikiti\CMS\ControlPlane\Plugin;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Plugin\PluginManager;

/**
 * Reconciles Control Plane plugin policies on a Remote Site Runtime
 * idempotently via `runtime_command_receipts`, delegating lifecycle operations
 * to {@see PluginManager} so all supply-chain checks and migrations execute
 * against this runtime's own isolated database.
 */
final readonly class RuntimePluginReconciler
{
	public function __construct(
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
		private PluginManager $pluginManager,
		private AuditRecorder $auditRecorder,
	) {
	}

	/**
	 * @param list<array{pluginSlug: string, desiredState: string, pinnedVersion?: string|null}> $policies
	 *
	 * @return array{applied: bool, status: string, pluginsHash: string}
	 */
	public function reconcile(string $commandId, array $policies): array
	{
		$receiptsTable = $this->tableNames->resolve('runtime_command_receipts');
		$existing = $this->connection->fetchOne(
			sprintf('SELECT status FROM %s WHERE command_id = :id', $receiptsTable),
			['id' => $commandId],
		);
		if (false !== $existing) {
			return [
				'applied' => false,
				'status' => (string) $existing,
				'pluginsHash' => $this->computeInstalledPluginsHash(),
			];
		}

		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$expiresAt = $now->modify('+7 days');

		$errors = [];
		foreach ($policies as $policy) {
			$slug = $policy['pluginSlug'];
			$state = $policy['desiredState'];
			if ('' === $slug) {
				continue;
			}
			try {
				if ('enabled' === $state) {
					$this->pluginManager->activate($slug);
				} elseif ('disabled' === $state) {
					$this->pluginManager->disable($slug);
				} elseif ('removed' === $state) {
					$this->pluginManager->remove($slug);
				}
			} catch (\Throwable $e) {
				$errors[] = sprintf('%s: %s', $slug, $e->getMessage());
			}
		}

		$status = [] === $errors ? 'acked' : 'failed';
		$this->connection->insert($receiptsTable, [
			'command_id' => $commandId,
			'command_type' => 'reconcile_plugins',
			'status' => $status,
			'processed_at' => $now->format('Y-m-d H:i:sP'),
			'expires_at' => $expiresAt->format('Y-m-d H:i:sP'),
		]);

		$pluginsHash = $this->computeInstalledPluginsHash();
		$this->auditRecorder->record(
			summary: sprintf('Reconciled %d plugin policies on Site Runtime (status: %s).', count($policies), $status),
			action: 'runtime_plugins_reconciled',
			objectType: 'runtime',
			details: ['command_id' => $commandId, 'status' => $status, 'plugins_hash' => $pluginsHash, 'errors' => $errors],
			actorType: 'system',
		);

		return [
			'applied' => true,
			'status' => $status,
			'pluginsHash' => $pluginsHash,
		];
	}

	public function computeInstalledPluginsHash(): string
	{
		$installed = array_keys($this->pluginManager->getInstalled());
		sort($installed);

		return hash('sha256', implode(',', $installed));
	}
}
