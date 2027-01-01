<?php

declare(strict_types=1);

namespace iikiti\CMS\ControlPlane\Auth;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Runtime\RuntimeModeContext;
use Symfony\Component\Uid\Uuid;

/**
 * Enqueues `revoke_user_sessions` commands for all active Remote Site Runtimes
 * when a user is deactivated on the Control Plane (covering both standalone
 * and nested-transaction deactivation paths).
 */
final readonly class ControlPlaneSessionRevocationDispatcher
{
	public function __construct(
		private RuntimeModeContext $runtimeMode,
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
	) {
	}

	public function dispatchForUser(User $user, string $source): int
	{
		if (!$this->runtimeMode->isControlPlane()) {
			return 0;
		}
		$userUuid = $user->getUuid() ?? '';
		if ('' === $userUuid) {
			return 0;
		}

		$runtimesTable = $this->tableNames->resolve('cp_site_runtimes');
		$commandsTable = $this->tableNames->resolve('cp_runtime_commands');
		$nowSql = new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->format('Y-m-d H:i:sP');

		$runtimes = $this->connection->fetchAllAssociative(
			sprintf("SELECT id FROM %s WHERE status IN ('active', 'degraded', 'draining')", $runtimesTable),
		);
		foreach ($runtimes as $runtime) {
			$this->connection->insert($commandsTable, [
				'id' => Uuid::v7()->toRfc4122(),
				'runtime_id' => (int) $runtime['id'],
				'command_type' => 'revoke_user_sessions',
				'payload_json' => json_encode(['userUuid' => $userUuid, 'source' => $source], JSON_THROW_ON_ERROR),
				'status' => 'pending',
				'attempt_count' => 0,
				'created_at' => $nowSql,
			]);
		}

		return count($runtimes);
	}
}
