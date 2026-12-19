<?php

declare(strict_types=1);

namespace iikiti\CMS\Plugin\Composer;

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
 * Manages per-plugin Composer packages inside an isolated `cms/extensions/vendor/` directory,
 * auto-synced with a `replace` map from root `vendor/composer/installed.json`.
 */
final class PluginComposerManager
{
	private const ADVISORY_LOCK_KEY = 'iikiti_plugin_composer_sync';

	public function __construct(
		#[Autowire('%kernel.project_dir%')]
		private readonly string $projectDir,
		private readonly PluginValidator $validator,
		private readonly PluginComposerRunnerInterface $runner,
		private readonly ?Connection $connection = null,
		private readonly ?AuditRecorder $auditRecorder = null,
		#[Autowire('%env(bool:PLUGIN_COMPOSER_AUTO_MANAGE)%')]
		private readonly bool $autoManage = true,
		#[Autowire('%env(bool:PLUGIN_ALLOW_THIRD_PARTY_COMPOSER)%')]
		private readonly bool $allowThirdPartyComposer = false,
	) {
	}

	/**
	 * Reconciles `cms/extensions/vendor/` against all active plugins' `composer_require` declarations.
	 *
	 * @param array<string, array{manifest: PluginManifest, source: PluginSource}> $activePlugins
	 */
	public function syncForActivePlugins(array $activePlugins, bool $dryRun = false): PluginComposerSyncResult
	{
		$rootPackages = $this->readRootInstalledPackages();
		$rootInstalled = $this->extractRootInstalledVersions($rootPackages);
		$rootProvides = $this->extractRootProvides($rootPackages, $rootInstalled);
		$desired = $this->resolveDesiredPackages($activePlugins, $rootInstalled);
		$extensionsDir = $this->getExtensionsDir();

		if (!$this->autoManage && !$dryRun) {
			$this->assertSatisfiedWithoutAutoManage($desired, $extensionsDir);

			return new PluginComposerSyncResult(false, false, false, $desired, 'Auto-manage disabled; all required packages verified.');
		}

		$composerPayload = $this->buildComposerJson($desired, $rootInstalled, $rootProvides);
		$encoded = json_encode($composerPayload, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n";
		$fingerprint = hash('sha256', $encoded);

		if ($dryRun) {
			return new PluginComposerSyncResult(false, [] === $desired, true, $desired, 'Dry run complete.');
		}

		if (!is_dir($extensionsDir)) {
			@mkdir($extensionsDir, 0o775, true);
		}

		$lockHandle = $this->acquireFileLock($extensionsDir.'/.composer-sync.lock');
		$pgLocked = false;
		try {
			$pgLocked = $this->acquirePgAdvisoryLock();
			$hashFile = $extensionsDir.'/.composer-sync.hash';
			$autoloadFile = $extensionsDir.'/vendor/autoload.php';
			$existingHash = is_file($hashFile) ? trim((string) file_get_contents($hashFile)) : '';

			if ([] === $desired) {
				$pruned = $this->pruneIsolatedVendor($extensionsDir);
				if ($pruned) {
					$this->auditSync('Pruned unused plugin Composer packages', []);
				}

				return new PluginComposerSyncResult($pruned, $pruned, false, [], $pruned ? 'Pruned unused plugin Composer packages.' : 'No plugin Composer packages required.');
			}

			if ($existingHash === $fingerprint && is_file($autoloadFile)) {
				return new PluginComposerSyncResult(false, false, false, $desired, 'Plugin Composer packages already up to date.');
			}

			$composerFile = $extensionsDir.'/composer.json';
			$lockFile = $extensionsDir.'/composer.lock';
			$prevComposer = is_file($composerFile) ? file_get_contents($composerFile) : false;
			$prevLock = is_file($lockFile) ? file_get_contents($lockFile) : false;

			file_put_contents($composerFile, $encoded);
			$result = $this->runner->runUpdate($extensionsDir, $this->projectDir.'/var/cache/composer');

			if (0 !== $result['exitCode']) {
				// Atomic rollback on failure.
				if (false !== $prevComposer) {
					file_put_contents($composerFile, $prevComposer);
				} else {
					@unlink($composerFile);
				}
				if (false !== $prevLock) {
					file_put_contents($lockFile, $prevLock);
				} else {
					@unlink($lockFile);
				}
				@unlink($hashFile);

				throw new PluginDependencyException(sprintf('Failed to install plugin Composer packages (exit %d): %s', $result['exitCode'], '' !== trim($result['errorOutput']) ? trim($result['errorOutput']) : trim($result['output'])));
			}

			file_put_contents($hashFile, $fingerprint);
			if (function_exists('opcache_invalidate')) {
				foreach ([
					$autoloadFile,
					$extensionsDir.'/vendor/composer/autoload_namespaces.php',
					$extensionsDir.'/vendor/composer/autoload_psr4.php',
					$extensionsDir.'/vendor/composer/autoload_classmap.php',
					$extensionsDir.'/vendor/composer/autoload_files.php',
				] as $opcacheTarget) {
					if (is_file($opcacheTarget)) {
						@opcache_invalidate($opcacheTarget, true);
					}
				}
			}
			$this->auditSync(sprintf('Synced %d plugin Composer package(s)', count($desired)), $desired);

			return new PluginComposerSyncResult(true, false, false, $desired, 'Synced plugin Composer packages.');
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
			$this->validator->validateComposerRequire($manifest, $entry['source'], $this->allowThirdPartyComposer);
			foreach ($manifest->composerRequire as $pkg => $constraint) {
				$grouped[strtolower($pkg)][] = $constraint;
			}
		}

		$desired = [];
		ksort($grouped);
		foreach ($grouped as $pkg => $constraints) {
			$combined = implode(', ', array_values(array_unique($constraints)));
			if (isset($rootInstalled[$pkg])) {
				if (!Semver::satisfies($rootInstalled[$pkg], $combined)) {
					throw new PluginDependencyException(sprintf('Plugin Composer dependency "%s" (%s) conflicts with root installed version "%s".', $pkg, $combined, $rootInstalled[$pkg]));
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
		return $this->extractRootInstalledVersions($this->readRootInstalledPackages());
	}

	/**
	 * Reads concrete virtual `provide` entries from root `vendor/composer/installed.json`
	 * (e.g. `psr/http-client-implementation: 1.0`) so isolated plugin SDKs like `square/square`
	 * can resolve PSR virtual dependencies against packages already loaded in root `vendor/`.
	 *
	 * @param array<string, string> $rootInstalled
	 *
	 * @return array<string, string>
	 */
	public function readRootProvides(array $rootInstalled): array
	{
		return $this->extractRootProvides($this->readRootInstalledPackages(), $rootInstalled);
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private function readRootInstalledPackages(): array
	{
		$installedFile = $this->projectDir.'/vendor/composer/installed.json';
		if (!is_file($installedFile)) {
			return [];
		}

		$decoded = json_decode((string) file_get_contents($installedFile), true);
		$packages = is_array($decoded) && is_array($decoded['packages'] ?? null) ?
			$decoded['packages'] :
			(is_array($decoded) ? $decoded : []);

		/** @var list<array<string, mixed>> $result */
		$result = [];
		foreach ($packages as $pkg) {
			if (is_array($pkg)) {
				$result[] = $pkg;
			}
		}

		return $result;
	}

	/**
	 * @param list<array<string, mixed>> $packages
	 *
	 * @return array<string, string>
	 */
	private function extractRootInstalledVersions(array $packages): array
	{
		$installed = [];
		foreach ($packages as $pkg) {
			if (is_string($pkg['name'] ?? null) && is_string($pkg['version'] ?? null)) {
				$installed[strtolower($pkg['name'])] = $pkg['version'];
			}
		}

		$rootComposerFile = $this->projectDir.'/composer.json';
		if (is_file($rootComposerFile)) {
			$rootComposer = json_decode((string) file_get_contents($rootComposerFile), true);
			if (is_array($rootComposer) && is_array($rootComposer['replace'] ?? null)) {
				foreach ($rootComposer['replace'] as $name => $ver) {
					if (!is_string($name) || !is_string($ver) || isset($installed[strtolower($name)])) {
						continue;
					}
					$trimmedVer = trim($ver);
					if ('*' === $trimmedVer || 'self.version' === strtolower($trimmedVer) || str_contains($trimmedVer, '*')) {
						continue;
					}
					$installed[strtolower($name)] = $trimmedVer;
				}
			}
		}

		ksort($installed);

		return $installed;
	}

	/**
	 * @param list<array<string, mixed>> $packages
	 * @param array<string, string>      $rootInstalled
	 *
	 * @return array<string, string>
	 */
	private function extractRootProvides(array $packages, array $rootInstalled): array
	{
		$provided = [];
		foreach ($packages as $pkg) {
			if (!is_array($pkg['provide'] ?? null)) {
				continue;
			}
			$pkgVersion = is_string($pkg['version'] ?? null) ? trim($pkg['version']) : '';
			foreach ($pkg['provide'] as $name => $rawConstraint) {
				if (!is_string($name) || !is_string($rawConstraint)) {
					continue;
				}
				$lowerName = strtolower($name);
				// Never emit platform/non-vendor names or shadow real installed packages.
				if (
					isset($rootInstalled[$lowerName]) ||
					!str_contains($lowerName, '/') ||
					'php' === $lowerName ||
					str_starts_with($lowerName, 'ext-') ||
					str_starts_with($lowerName, 'lib-') ||
					str_starts_with($lowerName, 'composer-')
				) {
					continue;
				}
				foreach (explode('|', $rawConstraint) as $part) {
					$candidate = trim($part);
					if ('self.version' === strtolower($candidate)) {
						$candidate = $pkgVersion;
					}
					if ('' === $candidate || str_contains($candidate, '*') || 1 !== preg_match('/^v?\d+(?:\.\d+){0,3}$/i', $candidate)) {
						continue;
					}
					$normalized = ltrim($candidate, 'vV');
					if (!isset($provided[$lowerName]) || version_compare($normalized, $provided[$lowerName], '>')) {
						$provided[$lowerName] = $normalized;
					}
				}
			}
		}

		ksort($provided);

		return $provided;
	}

	/**
	 * @param array<string, string> $desired
	 * @param array<string, string> $rootInstalled
	 * @param array<string, string> $rootProvides
	 *
	 * @return array<string, mixed>
	 */
	public function buildComposerJson(array $desired, array $rootInstalled, array $rootProvides = []): array
	{
		$payload = [
			'name' => 'iikiti/plugin-packages',
			'type' => 'project',
			'private' => true,
			'config' => [
				'allow-plugins' => false,
				'secure-http' => true,
				'sort-packages' => true,
				'optimize-autoloader' => true,
				'audit' => ['block-insecure' => true],
				'platform' => [
					'php' => PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION.'.'.PHP_RELEASE_VERSION,
				],
			],
			'replace' => $rootInstalled,
			'require' => $desired,
		];
		if ([] !== $rootProvides) {
			$payload['provide'] = $rootProvides;
		}

		return $payload;
	}

	/**
	 * @param array<string, string> $desired
	 */
	private function assertSatisfiedWithoutAutoManage(array $desired, string $extensionsDir): void
	{
		if ([] === $desired) {
			return;
		}
		$installedFile = $extensionsDir.'/vendor/composer/installed.json';
		$pluginInstalled = [];
		if (is_file($installedFile)) {
			$decoded = json_decode((string) file_get_contents($installedFile), true);
			$packages = is_array($decoded) && is_array($decoded['packages'] ?? null) ?
				$decoded['packages'] :
				(is_array($decoded) ? $decoded : []);
			foreach ($packages as $pkg) {
				if (is_array($pkg) && is_string($pkg['name'] ?? null) && is_string($pkg['version'] ?? null)) {
					$pluginInstalled[strtolower($pkg['name'])] = $pkg['version'];
				}
			}
		}

		foreach ($desired as $pkg => $constraint) {
			if (!isset($pluginInstalled[$pkg]) || !Semver::satisfies($pluginInstalled[$pkg], $constraint)) {
				throw new PluginDependencyException(sprintf('Missing required plugin Composer package "%s" (%s) while PLUGIN_COMPOSER_AUTO_MANAGE is disabled. Run "php bin/console iikiti:plugin:sync-packages" during build/deploy.', $pkg, $constraint));
			}
		}
	}

	private function pruneIsolatedVendor(string $extensionsDir): bool
	{
		$fs = new Filesystem();
		$targets = [
			$extensionsDir.'/vendor',
			$extensionsDir.'/composer.json',
			$extensionsDir.'/composer.lock',
			$extensionsDir.'/.composer-sync.hash',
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
			throw new PluginDependencyException(sprintf('Unable to open Composer sync lock file "%s".', $lockPath));
		}
		if (!flock($handle, LOCK_EX)) {
			fclose($handle);
			throw new PluginDependencyException('Unable to acquire Composer sync file lock.');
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

		throw new PluginDependencyException('Another plugin Composer sync is currently in progress. Please retry shortly.');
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
			objectType: 'plugin_composer_packages',
			details: ['packages' => $packages],
			actorType: 'system',
		);
	}

	private function getExtensionsDir(): string
	{
		return $this->projectDir.'/cms/extensions';
	}
}
