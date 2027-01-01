<?php

declare(strict_types=1);

namespace iikiti\CMS\Runtime;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\TableNotFoundException;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Enforces that creating more than one site requires the Distributed Control
 * Plane (`APPLICATION_ROLE=control_plane`).
 *
 * Single-site monolithic `api` installs are still allowed to create their
 * initial site; existing multi-site `api` installs remain grandfathered for
 * reads and management, but cannot create additional sites until migrated.
 */
final readonly class MultiSiteControlPlaneGuard
{
	public function __construct(
		private RuntimeModeContext $runtimeMode,
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
		#[Autowire('%kernel.environment%')]
		private string $environment = 'prod',
		#[Autowire('%allow_local_multisite_for_tests%')]
		private bool $allowLocalMultisiteForTests = false,
	) {
	}

	public function assertCanCreateSite(): void
	{
		if ($this->runtimeMode->isControlPlane()) {
			return;
		}

		if ($this->runtimeMode->isSiteRuntime()) {
			throw new AccessDeniedHttpException('Creating sites is managed by the Control Plane and is disabled on a Site Runtime.');
		}

		$siteCount = $this->countExistingSites();
		if ($siteCount < 1) {
			return;
		}

		// Non-production escape hatch strictly for legacy multi-site test fixtures.
		if ('prod' !== $this->environment && $this->allowLocalMultisiteForTests) {
			return;
		}

		throw new AccessDeniedHttpException('Creating more than one site requires the Distributed Control Plane (APPLICATION_ROLE=control_plane). Migrate existing sites via iikiti:site:extract and iikiti:site:adopt.');
	}

	private function countExistingSites(): int
	{
		try {
			$lookupTable = $this->tableNames->resolve('object_lookup');
			$count = $this->connection->fetchOne(sprintf("SELECT COUNT(*) FROM %s WHERE type = 'site'", $lookupTable));

			return is_numeric($count) ? (int) $count : 0;
		} catch (TableNotFoundException) {
			return 0;
		}
	}
}
