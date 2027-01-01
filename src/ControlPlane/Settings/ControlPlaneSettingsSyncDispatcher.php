<?php

declare(strict_types=1);

namespace iikiti\CMS\ControlPlane\Settings;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Runtime\RuntimeModeContext;
use iikiti\CMS\Settings\Schema\RuntimeVisibility;
use iikiti\CMS\Settings\Schema\SettingsScope;
use iikiti\CMS\Settings\SettingsSchemaRegistry;
use Symfony\Component\Uid\Uuid;

/**
 * Enqueues post-commit `sync_settings` commands on the Control Plane whenever
 * a `SharedReadOnly` or `SiteScopedSecret` application setting is committed.
 */
final readonly class ControlPlaneSettingsSyncDispatcher
{
	public function __construct(
		private RuntimeModeContext $runtimeMode,
		private SettingsSchemaRegistry $schemaRegistry,
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
	) {
	}

	public function onSettingsCommitted(SettingsScope $scope, int $targetId, string $namespace): void
	{
		if (!$this->runtimeMode->isControlPlane()) {
			return;
		}
		if (SettingsScope::Application !== $scope && SettingsScope::Site !== $scope) {
			return;
		}

		$schema = $this->schemaRegistry->get($namespace);
		if (null === $schema || RuntimeVisibility::None === $schema->runtimeVisibility) {
			return;
		}

		$runtimesTable = $this->tableNames->resolve('cp_site_runtimes');
		$commandsTable = $this->tableNames->resolve('cp_runtime_commands');
		$nowSql = new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->format('Y-m-d H:i:sP');

		$sql = SettingsScope::Site === $scope ?
			sprintf("SELECT id FROM %s WHERE status = 'active' AND site_id = :siteId", $runtimesTable) :
			sprintf("SELECT id FROM %s WHERE status = 'active'", $runtimesTable);
		$params = SettingsScope::Site === $scope ? ['siteId' => $targetId] : [];

		$runtimes = $this->connection->fetchAllAssociative($sql, $params);
		foreach ($runtimes as $runtime) {
			$this->connection->insert($commandsTable, [
				'id' => Uuid::v7()->toRfc4122(),
				'runtime_id' => (int) $runtime['id'],
				'command_type' => 'sync_settings',
				'payload_json' => json_encode(['namespace' => $namespace, 'scope' => $scope->value], JSON_THROW_ON_ERROR),
				'status' => 'pending',
				'attempt_count' => 0,
				'created_at' => $nowSql,
			]);
		}
	}
}
