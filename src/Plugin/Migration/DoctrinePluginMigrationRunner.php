<?php

declare(strict_types=1);

namespace iikiti\CMS\Plugin\Migration;

use Doctrine\DBAL\Connection;
use Doctrine\Migrations\Configuration\Configuration;
use Doctrine\Migrations\Configuration\Connection\ExistingConnection;
use Doctrine\Migrations\Configuration\Migration\ExistingConfiguration;
use Doctrine\Migrations\DependencyFactory;
use Doctrine\Migrations\Metadata\Storage\TableMetadataStorageConfiguration;
use Doctrine\Migrations\MigratorConfiguration;
use Doctrine\Migrations\Version\Direction;
use Doctrine\Migrations\Version\Version;

/**
 * Executes Doctrine Migrations strictly scoped to a single plugin's migration namespace
 * against the shared `doctrine_migration_versions` metadata table.
 */
final readonly class DoctrinePluginMigrationRunner implements PluginMigrationRunnerInterface
{
	public function __construct(
		private Connection $connection,
	) {
	}

	#[\Override]
	public function getStatus(string $namespace, string $migrationsDir): array
	{
		$factory = $this->buildDependencyFactory($namespace, $migrationsDir);

		return $this->computeStatus($factory, $namespace);
	}

	#[\Override]
	public function migrateUp(string $namespace, string $migrationsDir, bool $dryRun = false): array
	{
		$factory = $this->buildDependencyFactory($namespace, $migrationsDir);
		$status = $this->computeStatus($factory, $namespace);
		if ([] === $status['pending']) {
			return [];
		}

		$versions = array_map(static fn (string $v): Version => new Version($v), $status['pending']);
		$plan = $factory->getMigrationPlanCalculator()->getPlanForVersions($versions, Direction::UP);

		$config = new MigratorConfiguration()->
			setDryRun($dryRun)->
			setAllOrNothing(true);

		$factory->getMigrator()->migrate($plan, $config);

		return $status['pending'];
	}

	#[\Override]
	public function migrateDown(string $namespace, string $migrationsDir, bool $dryRun = false): array
	{
		$factory = $this->buildDependencyFactory($namespace, $migrationsDir);
		$status = $this->computeStatus($factory, $namespace);
		$availableSet = array_flip($status['available']);
		// Strictly intersect with this plugin's available namespace versions so core/other plugins can NEVER be touched.
		$toRevert = array_values(array_filter(
			$status['executed'],
			static fn (string $ver): bool => isset($availableSet[$ver]),
		));
		if ([] === $toRevert) {
			return [];
		}

		rsort($toRevert);
		$versions = array_map(static fn (string $v): Version => new Version($v), $toRevert);
		$plan = $factory->getMigrationPlanCalculator()->getPlanForVersions($versions, Direction::DOWN);

		$config = new MigratorConfiguration()->
			setDryRun($dryRun)->
			setAllOrNothing(true);

		$factory->getMigrator()->migrate($plan, $config);

		return $toRevert;
	}

	#[\Override]
	public function previewUp(string $namespace, string $migrationsDir): array
	{
		$factory = $this->buildDependencyFactory($namespace, $migrationsDir);
		$status = $this->computeStatus($factory, $namespace, allowInitializeMetadata: false);
		if ([] === $status['pending']) {
			return [];
		}

		$versions = array_map(static fn (string $v): Version => new Version($v), $status['pending']);
		$plan = $factory->getMigrationPlanCalculator()->getPlanForVersions($versions, Direction::UP);

		$config = new MigratorConfiguration()->
			setDryRun(true)->
			setAllOrNothing(false);

		$useSavepoint = $this->connection->isTransactionActive() && $this->connection->getDatabasePlatform()->supportsSavepoints();
		$savepoint = '';
		$startedTx = false;
		if ($useSavepoint) {
			$savepoint = 'iikiti_preview_mig_'.bin2hex(random_bytes(4));
			$this->connection->createSavepoint($savepoint);
		} elseif (!$this->connection->isTransactionActive()) {
			$this->connection->beginTransaction();
			$startedTx = true;
		}

		try {
			$executedSql = $factory->getMigrator()->migrate($plan, $config);
		} finally {
			if ($useSavepoint) {
				try {
					$this->connection->rollbackSavepoint($savepoint);
				} catch (\Throwable) {
					// Best-effort savepoint rollback.
				}
			} elseif ($startedTx && $this->connection->isTransactionActive()) {
				try {
					$this->connection->rollBack();
				} catch (\Throwable) {
					// Best-effort transaction rollback.
				}
			}
		}

		$statementsByVersion = [];
		foreach ($executedSql as $version => $queries) {
			$statementsByVersion[$version] = array_values(array_map(
				static fn ($query): string => $query->getStatement(),
				$queries,
			));
		}

		return $statementsByVersion;
	}

	#[\Override]
	public function migrateDownVersions(string $namespace, string $migrationsDir, array $versions, bool $dryRun = false): array
	{
		if ([] === $versions) {
			return [];
		}

		$factory = $this->buildDependencyFactory($namespace, $migrationsDir);
		$status = $this->computeStatus($factory, $namespace);
		$availableSet = array_flip($status['available']);
		$executedSet = array_flip($status['executed']);

		$toRevert = array_values(array_unique(array_filter(
			$versions,
			static fn (string $ver): bool => isset($availableSet[$ver], $executedSet[$ver]),
		)));
		if ([] === $toRevert) {
			return [];
		}

		rsort($toRevert);
		$versionObjects = array_map(static fn (string $v): Version => new Version($v), $toRevert);
		$plan = $factory->getMigrationPlanCalculator()->getPlanForVersions($versionObjects, Direction::DOWN);

		$config = new MigratorConfiguration()->
			setDryRun($dryRun)->
			setAllOrNothing(true);

		$factory->getMigrator()->migrate($plan, $config);

		return $toRevert;
	}

	/**
	 * @return array{available: list<string>, executed: list<string>, pending: list<string>}
	 */
	private function computeStatus(DependencyFactory $factory, string $namespace, bool $allowInitializeMetadata = true): array
	{
		if ($allowInitializeMetadata) {
			$factory->getMetadataStorage()->ensureInitialized();
		}

		$prefix = rtrim($namespace, '\\').'\\';

		$available = [];
		foreach ($factory->getMigrationRepository()->getMigrations()->getItems() as $migration) {
			$ver = (string) $migration->getVersion();
			if (str_starts_with($ver, $prefix)) {
				$available[] = $ver;
			}
		}
		sort($available);

		$executed = [];
		try {
			foreach ($factory->getMetadataStorage()->getExecutedMigrations()->getItems() as $exec) {
				$ver = (string) $exec->getVersion();
				if (str_starts_with($ver, $prefix)) {
					$executed[] = $ver;
				}
			}
		} catch (\Throwable $exception) {
			if ($allowInitializeMetadata) {
				throw $exception;
			}
			// Metadata table does not exist yet during read-only dry-run preview; treat all available as pending.
		}
		sort($executed);

		$executedSet = array_flip($executed);
		$pending = array_values(array_filter(
			$available,
			static fn (string $ver): bool => !isset($executedSet[$ver]),
		));

		return [
			'available' => $available,
			'executed' => $executed,
			'pending' => $pending,
		];
	}

	private function buildDependencyFactory(string $namespace, string $migrationsDir): DependencyFactory
	{
		$storage = new TableMetadataStorageConfiguration();
		$storage->setTableName('doctrine_migration_versions');
		$storage->setVersionColumnName('version');
		$storage->setVersionColumnLength(191);
		$storage->setExecutedAtColumnName('executed_at');
		$storage->setExecutionTimeColumnName('execution_time');

		$configuration = new Configuration();
		$configuration->addMigrationsDirectory($namespace, $migrationsDir);
		$configuration->setAllOrNothing(true);
		$configuration->setTransactional(true);
		$configuration->setMetadataStorageConfiguration($storage);

		return DependencyFactory::fromConnection(
			new ExistingConfiguration($configuration),
			new ExistingConnection($this->connection),
		);
	}
}
