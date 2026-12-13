<?php

declare(strict_types=1);

namespace iikiti\CMS\Plugin\Npm;

use Composer\Semver\Semver;
use Doctrine\DBAL\Connection;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Plugin\Exception\PluginDependencyException;
use iikiti\CMS\Plugin\PluginManifest;
use iikiti\CMS\Plugin\PluginSource;
use iikiti\CMS\Plugin\PluginValidator;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Manages per-plugin JS (Bun/npm) packages inside an isolated `cms/extensions/node_modules/`
 * directory without mutating root `package.json` or `bun.lock`.
 */
final class PluginNpmManager
{
	private const ADVISORY_LOCK_KEY = 'iikiti_plugin_npm_sync';
	private const NPMRC_CONTENT = "registry=https://registry.npmjs.org/\nignore-scripts=true\nfund=false\n";

	public function __construct(
		#[Autowire('%kernel.project_dir%')]
		private readonly string $projectDir,
		private readonly PluginValidator $validator,
		private readonly PluginNpmRunnerInterface $runner,
		private readonly ?Connection $connection = null,
		private readonly ?AuditRecorder $auditRecorder = null,
		#[Autowire('%env(bool:PLUGIN_NPM_AUTO_MANAGE)%')]
		private readonly bool $autoManage = true,
		#[Autowire('%env(bool:PLUGIN_ALLOW_THIRD_PARTY_NPM)%')]
		private readonly bool $allowThirdPartyNpm = false,
	) {
	}

	/**
	 * Reconciles `cms/extensions/node_modules/` against all active plugins' `npm_require` declarations.
	 *
	 * @param array<string, array{manifest: PluginManifest, source: PluginSource}> $activePlugins
	 */
	public function syncForActivePlugins(array $activePlugins, bool $dryRun = false): PluginNpmSyncResult
	{
		$rootInstalled = $this->readRootInstalled();
		$desired = $this->resolveDesiredPackages($activePlugins, $rootInstalled);
		$extensionsDir = $this->getExtensionsDir();

		if (!$this->autoManage && !$dryRun) {
			$this->assertSatisfiedWithoutAutoManage($desired, $extensionsDir);

			return new PluginNpmSyncResult(false, false, false, $desired, 'Auto-manage disabled; all required JS packages verified.');
		}

		$packagePayload = [
			'name' => 'iikiti-plugin-packages',
			'private' => true,
			'dependencies' => $desired,
		];
		$encoded = json_encode($packagePayload, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n";
		$fingerprint = hash('sha256', $encoded);

		if ($dryRun) {
			return new PluginNpmSyncResult(false, [] === $desired, true, $desired, 'Dry run complete.');
		}

		if (!is_dir($extensionsDir)) {
			@mkdir($extensionsDir, 0775, true);
		}

		$lockHandle = $this->acquireFileLock($extensionsDir.'/.npm-sync.lock');
		$pgLocked = false;
		try {
			$pgLocked = $this->acquirePgAdvisoryLock();
			$hashFile = $extensionsDir.'/.npm-sync.hash';
			$nodeModulesDir = $extensionsDir.'/node_modules';
			$existingHash = is_file($hashFile) ? trim((string) file_get_contents($hashFile)) : '';

			if ([] === $desired) {
				$pruned = $this->pruneIsolatedNodeModules($extensionsDir);
				if ($pruned) {
					$this->auditSync('Pruned unused plugin JS packages', []);
				}

				return new PluginNpmSyncResult($pruned, $pruned, false, [], $pruned ? 'Pruned unused plugin JS packages.' : 'No plugin JS packages required.');
			}

			if ($existingHash === $fingerprint && is_dir($nodeModulesDir)) {
				return new PluginNpmSyncResult(false, false, false, $desired, 'Plugin JS packages already up to date.');
			}

			$packageFile = $extensionsDir.'/package.json';
			$bunLockFile = $extensionsDir.'/bun.lock';
			$npmLockFile = $extensionsDir.'/package-lock.json';
			$npmrcFile = $extensionsDir.'/.npmrc';

			$prevPkg = is_file($packageFile) ? file_get_contents($packageFile) : false;
			$prevBunLock = is_file($bunLockFile) ? file_get_contents($bunLockFile) : false;
			$prevNpmLock = is_file($npmLockFile) ? file_get_contents($npmLockFile) : false;

			file_put_contents($npmrcFile, self::NPMRC_CONTENT);
			file_put_contents($packageFile, $encoded);

			$result = $this->runner->runInstall($extensionsDir, $this->projectDir.'/var/cache');

			if (0 !== $result['exitCode']) {
				// Atomic rollback on failure.
				if (false !== $prevPkg) {
					file_put_contents($packageFile, $prevPkg);
				} else {
					@unlink($packageFile);
				}
				if (false !== $prevBunLock) {
					file_put_contents($bunLockFile, $prevBunLock);
				} else {
					@unlink($bunLockFile);
				}
				if (false !== $prevNpmLock) {
					file_put_contents($npmLockFile, $prevNpmLock);
				} else {
					@unlink($npmLockFile);
				}
				@unlink($hashFile);

				throw new PluginDependencyException(sprintf(
					'Failed to install plugin JS packages (exit %d): %s',
					$result['exitCode'],
					'' !== trim($result['errorOutput']) ? trim($result['errorOutput']) : trim($result['output']),
				));
			}

			file_put_contents($hashFile, $fingerprint);
			$this->auditSync(sprintf('Synced %d plugin JS package(s)', count($desired)), $desired);

			return new PluginNpmSyncResult(true, false, false, $desired, 'Synced plugin JS packages.');
		} finally {
			// Strict LIFO lock release.
			if ($pgLocked) {
				$this->releasePgAdvisoryLock();
			}
			flock($lockHandle, LOCK_UN);
			fclose($lockHandle);
		}
	}

	/**
	 * @param array<string, array{manifest: PluginManifest, source: PluginSource}> $activePlugins
	 * @param array<string, string>                                                $rootInstalled
	 *
	 * @return array<string, string>
	 */
	public function resolveDesiredPackages(array $activePlugins, array $rootInstalled): array
	{
		/** @var array<string, list<string>> $grouped */
		$grouped = [];
		foreach ($activePlugins as $entry) {
			$manifest = $entry['manifest'];
			$this->validator->validateNpmRequire($manifest, $entry['source'], $this->allowThirdPartyNpm);
			foreach ($manifest->npmRequire as $pkg => $constraint) {
				$grouped[$pkg][] = $constraint;
			}
		}

		$desired = [];
		ksort($grouped);
		foreach ($grouped as $pkg => $constraints) {
			$combined = implode(' ', array_values(array_unique($constraints)));
			if (isset($rootInstalled[$pkg])) {
				$semverCombined = implode(', ', array_values(array_unique($constraints)));
				if (!Semver::satisfies($rootInstalled[$pkg], $semverCombined)) {
					throw new PluginDependencyException(sprintf(
						'Plugin JS dependency "%s" (%s) conflicts with root installed version "%s".',
						$pkg,
						$combined,
						$rootInstalled[$pkg],
					));
				}
				continue;
			}
			$desired[$pkg] = $combined;
		}

		return $desired;
	}

	/**
	 * @return array<string, string>
	 */
	public function readRootInstalled(): array
	{
		$installed = [];
		$rootPkgFile = $this->projectDir.'/package.json';
		if (!is_file($rootPkgFile)) {
			return [];
		}
		$decoded = json_decode((string) file_get_contents($rootPkgFile), true);
		if (!is_array($decoded)) {
			return [];
		}

		$names = [];
		foreach (['dependencies', 'devDependencies'] as $section) {
			if (is_array($decoded[$section] ?? null)) {
				foreach (array_keys($decoded[$section]) as $name) {
					if (is_string($name)) {
						$names[$name] = true;
					}
				}
			}
		}

		foreach (array_keys($names) as $name) {
			$pkgJson = $this->projectDir.'/node_modules/'.$name.'/package.json';
			if (!is_file($pkgJson)) {
				continue;
			}
			$meta = json_decode((string) file_get_contents($pkgJson), true);
			if (is_array($meta) && is_string($meta['version'] ?? null) && '' !== $meta['version']) {
				$installed[$name] = $meta['version'];
			}
		}

		ksort($installed);

		return $installed;
	}

	/**
	 * @param array<string, string> $desired
	 */
	private function assertSatisfiedWithoutAutoManage(array $desired, string $extensionsDir): void
	{
		foreach ($desired as $pkg => $constraint) {
			$pkgJson = $extensionsDir.'/node_modules/'.$pkg.'/package.json';
			if (!is_file($pkgJson)) {
				throw new PluginDependencyException(sprintf(
					'Missing required plugin JS package "%s" (%s) while PLUGIN_NPM_AUTO_MANAGE is disabled. Run "php bin/console iikiti:plugin:sync-packages" during build/deploy.',
					$pkg,
					$constraint,
				));
			}
			$meta = json_decode((string) file_get_contents($pkgJson), true);
			$installedVersion = is_array($meta) && is_string($meta['version'] ?? null) ? $meta['version'] : '';
			try {
				if ('' === $installedVersion || !Semver::satisfies($installedVersion, $constraint)) {
					throw new PluginDependencyException(sprintf(
						'Installed plugin JS package "%s" (%s) does not satisfy constraint "%s" while PLUGIN_NPM_AUTO_MANAGE is disabled.',
						$pkg,
						'' !== $installedVersion ? $installedVersion : 'unknown',
						$constraint,
					));
				}
			} catch (\UnexpectedValueException $e) {
				throw new PluginDependencyException(sprintf('Unable to verify plugin JS package "%s" version "%s" against "%s".', $pkg, $installedVersion, $constraint), 0, $e);
			}
		}
	}

	private function pruneIsolatedNodeModules(string $extensionsDir): bool
	{
		$fs = new Filesystem();
		$targets = [
			$extensionsDir.'/node_modules',
			$extensionsDir.'/package.json',
			$extensionsDir.'/package-lock.json',
			$extensionsDir.'/bun.lock',
			$extensionsDir.'/.npmrc',
			$extensionsDir.'/.npm-sync.hash',
		];
		$removed = false;
		foreach ($targets as $target) {
			if ($fs->exists($target)) {
				$fs->remove($target);
				$removed = true;
			}
		}

		return $removed;
	}

	/** @return resource */
	private function acquireFileLock(string $lockPath)
	{
		$handle = fopen($lockPath, 'c+');
		if (false === $handle) {
			throw new PluginDependencyException(sprintf('Unable to open JS sync lock file "%s".', $lockPath));
		}
		if (!flock($handle, LOCK_EX)) {
			fclose($handle);
			throw new PluginDependencyException('Unable to acquire JS sync file lock.');
		}

		return $handle;
	}

	private function acquirePgAdvisoryLock(): bool
	{
		if (null === $this->connection) {
			return false;
		}
		for ($i = 0; $i < 20; ++$i) {
			$acquired = (bool) $this->connection->fetchOne(
				'SELECT pg_try_advisory_lock(hashtextextended(:lockKey, 0))',
				['lockKey' => self::ADVISORY_LOCK_KEY],
			);
			if ($acquired) {
				return true;
			}
			usleep(150_000);
		}

		throw new PluginDependencyException('Another plugin JS package sync is currently in progress. Please retry shortly.');
	}

	private function releasePgAdvisoryLock(): void
	{
		if (null === $this->connection) {
			return;
		}
		try {
			$this->connection->executeStatement(
				'SELECT pg_advisory_unlock(hashtextextended(:lockKey, 0))',
				['lockKey' => self::ADVISORY_LOCK_KEY],
			);
		} catch (\Throwable) {
			// Best-effort unlock.
		}
	}

	/**
	 * @param array<string, string> $packages
	 */
	private function auditSync(string $summary, array $packages): void
	{
		$this->auditRecorder?->record(
			summary: $summary,
			action: 'plugin_packages_synced',
			objectType: 'plugin_npm_packages',
			details: ['packages' => $packages],
			actorType: 'system',
		);
	}

	private function getExtensionsDir(): string
	{
		return $this->projectDir.'/cms/extensions';
	}
}
