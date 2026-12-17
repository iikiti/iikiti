<?php

declare(strict_types=1);

namespace iikiti\CMS\Plugin\Migration;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Plugin\Exception\PluginDependencyException;
use iikiti\CMS\Plugin\Exception\SecurityViolationException;
use iikiti\CMS\Plugin\PluginManifest;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Coordinates namespace-scoped database migrations for individual plugins with
 * path/namespace containment, PostgreSQL advisory locking, audit logging, and
 * immutable-deployment fail-closed mode (`PLUGIN_MIGRATIONS_AUTO_RUN`).
 */
final readonly class PluginMigrationManager
{
	public function __construct(
		private PluginMigrationRunnerInterface $runner,
		private ?Connection $connection = null,
		private ?AuditRecorder $auditRecorder = null,
		#[Autowire('%env(bool:PLUGIN_MIGRATIONS_AUTO_RUN)%')]
		private bool $autoRun = true,
	) {
	}

	public function getStatus(PluginManifest $manifest, string $pluginPath): PluginMigrationStatus
	{
		$namespace = $manifest->namespace.'\\Migrations';
		$migrationsDir = $this->resolveValidatedMigrationsDir($manifest, $pluginPath);
		if (null === $migrationsDir) {
			return new PluginMigrationStatus($manifest->slug, $namespace, [], [], []);
		}

		$status = $this->runner->getStatus($namespace, $migrationsDir);

		return new PluginMigrationStatus(
			slug: $manifest->slug,
			namespace: $namespace,
			available: $status['available'],
			executed: $status['executed'],
			pending: $status['pending'],
		);
	}

	public function migrateUp(
		PluginManifest $manifest,
		string $pluginPath,
		bool $dryRun = false,
		bool $isAuto = false,
	): PluginMigrationResult {
		$namespace = $manifest->namespace.'\\Migrations';
		$migrationsDir = $this->resolveValidatedMigrationsDir($manifest, $pluginPath);
		if (null === $migrationsDir) {
			return new PluginMigrationResult($manifest->slug, 'up', $dryRun, [], 'Plugin has no migrations directory.');
		}

		if ($isAuto && !$this->autoRun && !$dryRun) {
			$status = $this->runner->getStatus($namespace, $migrationsDir);
			if ([] !== $status['pending']) {
				throw new PluginDependencyException(sprintf('Plugin "%s" has %d pending database migration(s) while PLUGIN_MIGRATIONS_AUTO_RUN is disabled. Run "php bin/console iikiti:plugin:migrate-db %s" during deploy.', $manifest->slug, count($status['pending']), $manifest->slug));
			}

			return new PluginMigrationResult($manifest->slug, 'up', false, [], 'All plugin migrations already applied.');
		}

		$locked = $this->acquireAdvisoryLock($manifest->slug);
		try {
			$executed = $this->runner->migrateUp($namespace, $migrationsDir, $dryRun);
			if (!$dryRun && [] !== $executed) {
				$this->auditRecorder?->record(
					summary: sprintf('Executed %d database migration(s) for plugin "%s"', count($executed), $manifest->slug),
					action: 'plugin_migrations_executed',
					objectType: 'plugin_migrations',
					details: ['slug' => $manifest->slug, 'direction' => 'up', 'versions' => $executed],
					actorType: 'system',
				);
			}

			return new PluginMigrationResult(
				slug: $manifest->slug,
				direction: 'up',
				dryRun: $dryRun,
				executedVersions: $executed,
				message: [] === $executed ? 'No pending migrations.' : sprintf('Executed %d migration(s).', count($executed)),
			);
		} finally {
			if ($locked) {
				$this->releaseAdvisoryLock($manifest->slug);
			}
		}
	}

	public function migrateDown(
		PluginManifest $manifest,
		string $pluginPath,
		bool $dryRun = false,
	): PluginMigrationResult {
		$namespace = $manifest->namespace.'\\Migrations';
		$migrationsDir = $this->resolveValidatedMigrationsDir($manifest, $pluginPath);
		if (null === $migrationsDir) {
			return new PluginMigrationResult($manifest->slug, 'down', $dryRun, [], 'Plugin has no migrations directory.');
		}

		$locked = $this->acquireAdvisoryLock($manifest->slug);
		try {
			$reverted = $this->runner->migrateDown($namespace, $migrationsDir, $dryRun);
			if (!$dryRun && [] !== $reverted) {
				$this->auditRecorder?->record(
					summary: sprintf('Reverted %d database migration(s) for plugin "%s"', count($reverted), $manifest->slug),
					action: 'plugin_migrations_reverted',
					objectType: 'plugin_migrations',
					details: ['slug' => $manifest->slug, 'direction' => 'down', 'versions' => $reverted],
					actorType: 'system',
				);
			}

			return new PluginMigrationResult(
				slug: $manifest->slug,
				direction: 'down',
				dryRun: $dryRun,
				executedVersions: $reverted,
				message: [] === $reverted ? 'No executed migrations to revert.' : sprintf('Reverted %d migration(s).', count($reverted)),
			);
		} finally {
			if ($locked) {
				$this->releaseAdvisoryLock($manifest->slug);
			}
		}
	}

	public function previewUp(PluginManifest $manifest, string $pluginPath): PluginMigrationPreview
	{
		$namespace = $manifest->namespace.'\\Migrations';
		$migrationsDir = $this->resolveValidatedMigrationsDir($manifest, $pluginPath);
		if (null === $migrationsDir) {
			return new PluginMigrationPreview($manifest->slug, $namespace, [], [], $this->autoRun);
		}

		$statementsByVersion = $this->runner->previewUp($namespace, $migrationsDir);

		return new PluginMigrationPreview(
			slug: $manifest->slug,
			namespace: $namespace,
			pendingVersions: array_keys($statementsByVersion),
			statementsByVersion: $statementsByVersion,
			autoRunEnabled: $this->autoRun,
		);
	}

	/**
	 * @param list<string> $versions
	 */
	public function migrateDownVersions(
		PluginManifest $manifest,
		string $pluginPath,
		array $versions,
		bool $dryRun = false,
	): PluginMigrationResult {
		if ([] === $versions) {
			return new PluginMigrationResult($manifest->slug, 'down', $dryRun, [], 'No migrations specified to revert.');
		}

		$namespace = $manifest->namespace.'\\Migrations';
		$migrationsDir = $this->resolveValidatedMigrationsDir($manifest, $pluginPath);
		if (null === $migrationsDir) {
			return new PluginMigrationResult($manifest->slug, 'down', $dryRun, [], 'Plugin has no migrations directory.');
		}

		$locked = $this->acquireAdvisoryLock($manifest->slug);
		try {
			$reverted = $this->runner->migrateDownVersions($namespace, $migrationsDir, $versions, $dryRun);
			if (!$dryRun && [] !== $reverted) {
				$this->auditRecorder?->record(
					summary: sprintf('Reverted %d database migration(s) for plugin "%s"', count($reverted), $manifest->slug),
					action: 'plugin_migrations_reverted',
					objectType: 'plugin_migrations',
					details: ['slug' => $manifest->slug, 'direction' => 'down', 'versions' => $reverted],
					actorType: 'system',
				);
			}

			return new PluginMigrationResult(
				slug: $manifest->slug,
				direction: 'down',
				dryRun: $dryRun,
				executedVersions: $reverted,
				message: [] === $reverted ? 'No executed migrations to revert.' : sprintf('Reverted %d migration(s).', count($reverted)),
			);
		} finally {
			if ($locked) {
				$this->releaseAdvisoryLock($manifest->slug);
			}
		}
	}

	private function resolveValidatedMigrationsDir(PluginManifest $manifest, string $pluginPath): ?string
	{
		$migrationsDir = $pluginPath.'/migrations';
		if (!is_dir($migrationsDir)) {
			return null;
		}

		$realPlugin = realpath($pluginPath);
		$realMigrations = realpath($migrationsDir);
		if (false === $realPlugin || false === $realMigrations || !str_starts_with($realMigrations, $realPlugin.DIRECTORY_SEPARATOR)) {
			throw new SecurityViolationException(sprintf('Plugin "%s" migrations directory resolves outside the plugin root.', $manifest->slug));
		}

		$expectedNamespace = $manifest->namespace.'\\Migrations';
		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator($realMigrations, \FilesystemIterator::SKIP_DOTS),
			\RecursiveIteratorIterator::SELF_FIRST,
		);
		/** @var \SplFileInfo $entry */
		foreach ($iterator as $entry) {
			if ($entry->isLink()) {
				throw new SecurityViolationException(sprintf('Plugin "%s" migrations directory cannot contain symlinks ("%s").', $manifest->slug, $entry->getFilename()));
			}
			if ($entry->isDir()) {
				throw new SecurityViolationException(sprintf('Plugin "%s" migrations directory cannot contain subdirectories ("%s").', $manifest->slug, $entry->getFilename()));
			}
			if ('php' !== strtolower($entry->getExtension())) {
				continue;
			}
			$realFile = realpath($entry->getPathname());
			if (false === $realFile || !str_starts_with($realFile, $realMigrations.DIRECTORY_SEPARATOR)) {
				throw new SecurityViolationException(sprintf('Plugin "%s" migration file "%s" escapes migrations directory.', $manifest->slug, $entry->getFilename()));
			}
			$declaredNamespace = $this->extractSinglePhpNamespace((string) file_get_contents($realFile));
			if ($declaredNamespace !== $expectedNamespace) {
				throw new SecurityViolationException(sprintf('Plugin "%s" migration file "%s" must declare a single non-bracketed namespace "%s".', $manifest->slug, $entry->getFilename(), $expectedNamespace));
			}
		}

		return $realMigrations;
	}

	private function extractSinglePhpNamespace(string $contents): ?string
	{
		$tokens = \PhpToken::tokenize($contents);
		$namespaces = [];
		$count = count($tokens);
		for ($i = 0; $i < $count; ++$i) {
			if (T_NAMESPACE !== $tokens[$i]->id) {
				continue;
			}
			$name = '';
			$j = $i + 1;
			while ($j < $count) {
				$tok = $tokens[$j];
				if (';' === $tok->text) {
					break;
				}
				if ('{' === $tok->text) {
					// Disallow bracketed multi-namespace declarations.
					return null;
				}
				if (in_array($tok->id, [T_STRING, T_NAME_QUALIFIED, T_NS_SEPARATOR], true)) {
					$name .= $tok->text;
				}
				++$j;
			}
			$namespaces[] = trim($name, '\\');
		}

		return 1 === count($namespaces) && '' !== $namespaces[0] ? $namespaces[0] : null;
	}

	private function acquireAdvisoryLock(string $slug): bool
	{
		if (null === $this->connection) {
			return false;
		}
		$lockKey = 'iikiti_plugin_migrate:'.$slug;
		for ($i = 0; $i < 20; ++$i) {
			$acquired = (bool) $this->connection->fetchOne(
				'SELECT pg_try_advisory_lock(hashtextextended(:lockKey, 0))',
				['lockKey' => $lockKey],
			);
			if ($acquired) {
				return true;
			}
			usleep(150_000);
		}

		throw new PluginDependencyException(sprintf('Database migrations for plugin "%s" are already running in another worker.', $slug));
	}

	private function releaseAdvisoryLock(string $slug): void
	{
		if (null === $this->connection) {
			return;
		}
		try {
			$this->connection->executeStatement(
				'SELECT pg_advisory_unlock(hashtextextended(:lockKey, 0))',
				['lockKey' => 'iikiti_plugin_migrate:'.$slug],
			);
		} catch (\Throwable) {
			// Best-effort unlock.
		}
	}
}
