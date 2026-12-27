<?php

declare(strict_types=1);

namespace iikiti\CMS\Plugin;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Application;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Plugin\ExternalPluginSource;
use iikiti\CMS\Entity\Plugin\PluginRecord;
use iikiti\CMS\ORM\QueryBuilder as OrmQueryBuilder;
use iikiti\CMS\Plugin\Composer\PluginComposerManager;
use iikiti\CMS\Plugin\Composer\PluginComposerSyncResult;
use iikiti\CMS\Plugin\Exception\PluginActionConflictException;
use iikiti\CMS\Plugin\Exception\PluginContainerRebuildException;
use iikiti\CMS\Plugin\Exception\PluginDependencyException;
use iikiti\CMS\Plugin\Exception\PluginException;
use iikiti\CMS\Plugin\Exception\PluginNotFoundException;
use iikiti\CMS\Plugin\Exception\PluginPrimaryCategoryConflictException;
use iikiti\CMS\Plugin\Exception\SecurityViolationException;
use iikiti\CMS\Plugin\External\ExternalPluginCredentialStore;
use iikiti\CMS\Plugin\Lifecycle\PluginLifecycleHandler;
use iikiti\CMS\Plugin\Lifecycle\PluginPackageMutatedEvent;
use iikiti\CMS\Plugin\Migration\PluginMigrationManager;
use iikiti\CMS\Plugin\Migration\PluginMigrationResult;
use iikiti\CMS\Plugin\Migration\PluginMigrationStatus;
use iikiti\CMS\Plugin\Npm\PluginNpmManager;
use iikiti\CMS\Plugin\Npm\PluginNpmSyncResult;
use iikiti\CMS\Query\QueryBuilderFactory;
use iikiti\CMS\Repository\Plugin\ExternalPluginSourceRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Service\ResetInterface;

/**
 * High-level orchestration of the plugin lifecycle.
 *
 * Handles filesystem installation, per-site activation (logical enablement),
 * batch activation/update across every site, and lifecycle event dispatch. The
 * activation symlink in `cms/extensions/active/` is synchronised so that a
 * plugin's bundle is only compiled when it is active for at least one site.
 */
class PluginManager implements ResetInterface
{
	/** @var array<string,array{manifest:PluginManifest,path:string,installInfo:?PluginInstallInfo,builtIn?:bool}>|null */
	private ?array $installedCache = null;

	/** @var int re-entrant depth counter for the exclusive lifecycle file lock */
	private int $lifecycleLockDepth = 0;

	#[\Override]
	public function reset(): void
	{
		$this->installedCache = null;
	}

	public function __construct(
		private readonly PluginLoader $loader,
		private readonly PluginValidator $validator,
		private readonly PluginRegistry $registry,
		private readonly PluginActionMatcher $actionMatcher,
		private readonly PluginLifecycleHandler $lifecycle,
		private readonly PluginContainerRebuilder $rebuilder,
		private readonly QueryBuilderFactory $queryBuilderFactory,
		private readonly EntityManagerInterface $entityManager,
		#[Autowire('%kernel.environment%')]
		private readonly string $environment,
		#[Autowire('%iikiti.plugin.allow_non_approved%')]
		private readonly bool $allowNonApproved = false,
		private readonly ?LoggerInterface $logger = null,
		private readonly ?PluginComposerManager $composerManager = null,
		private readonly ?PluginNpmManager $npmManager = null,
		private readonly ?PluginMigrationManager $migrationManager = null,
		private readonly ?AuditRecorder $auditRecorder = null,
		private readonly PluginCategoryMatcher $categoryMatcher = new PluginCategoryMatcher(),
		#[Autowire('%iikiti.plugin.allow_external_sources%')]
		private readonly bool $allowExternalSources = false,
		private readonly ?ExternalPluginSourceRepository $externalSourceRepository = null,
		private readonly ?ExternalPluginCredentialStore $externalCredentialStore = null,
	) {
	}

	public function getMigrationStatus(string $slug): ?PluginMigrationStatus
	{
		if (null === $this->migrationManager) {
			return null;
		}
		$installed = $this->getInstalled();
		if (!isset($installed[$slug])) {
			throw new PluginNotFoundException(sprintf('Plugin "%s" is not installed.', $slug));
		}

		return $this->migrationManager->getStatus($installed[$slug]['manifest'], $installed[$slug]['path']);
	}

	public function migratePluginDb(string $slug, bool $down = false, bool $dryRun = false): PluginMigrationResult
	{
		if (null === $this->migrationManager) {
			throw new PluginException('PluginMigrationManager is not configured.');
		}
		$installed = $this->getInstalled();
		if (!isset($installed[$slug])) {
			throw new PluginNotFoundException(sprintf('Plugin "%s" is not installed.', $slug));
		}

		return $down ?
			$this->migrationManager->migrateDown($installed[$slug]['manifest'], $installed[$slug]['path'], $dryRun) :
			$this->migrationManager->migrateUp($installed[$slug]['manifest'], $installed[$slug]['path'], $dryRun, isAuto: false);
	}

	/**
	 * Synchronizes isolated plugin Composer (`cms/extensions/vendor/`) and JS (`cms/extensions/node_modules/`)
	 * packages for all currently active plugins (plus optional `$extraActiveSlugs` projected pre-flush).
	 *
	 * @param list<string> $extraActiveSlugs
	 *
	 * @return array{composer: ?PluginComposerSyncResult, npm: ?PluginNpmSyncResult}
	 */
	public function syncPluginPackages(
		array $extraActiveSlugs = [],
		bool $dryRun = false,
		bool $syncComposer = true,
		bool $syncNpm = true,
		bool $includeOptIn = false,
	): array {
		$active = $this->collectActivePluginPackages($extraActiveSlugs, $includeOptIn);
		$composerResult = null;
		$npmResult = null;

		if ($syncComposer && null !== $this->composerManager) {
			$composerResult = $this->composerManager->syncForActivePlugins($active, $dryRun);
			if ($composerResult->didMutate()) {
				$this->rebuilder->schedule();
			}
		}

		if ($syncNpm && null !== $this->npmManager) {
			$npmResult = $this->npmManager->syncForActivePlugins($active, $dryRun);
		}

		return ['composer' => $composerResult, 'npm' => $npmResult];
	}

	/**
	 * @param list<string> $extraActiveSlugs
	 *
	 * @return array<string, array{manifest: PluginManifest, source: PluginSource}>
	 */
	private function collectActivePluginPackages(array $extraActiveSlugs = [], bool $includeOptIn = false): array
	{
		$installed = $this->getInstalled();
		$extra = array_flip($extraActiveSlugs);
		$autoIncludeOptIn = $this->shouldAutoIncludeOptInPackages();
		$active = [];

		foreach ($installed as $slug => $entry) {
			$manifest = $entry['manifest'];
			if ([] === $manifest->composerRequire && [] === $manifest->npmRequire) {
				continue;
			}
			$source = $entry['installInfo']->source ?? (($entry['builtIn'] ?? false) ? PluginSource::BuiltIn : PluginSource::Manual);
			$isTrustedOptIn = PluginManifest::ACTIVATION_OPT_IN === $manifest->activationMode &&
				in_array($source, [PluginSource::BuiltIn, PluginSource::IikitiStore], true);
			$isProjected = isset($extra[$slug]);
			$isAppScoped = in_array($manifest->scope, [PluginManifest::SCOPE_APPLICATION, PluginManifest::SCOPE_BOTH], true);
			$isActive = $isProjected ||
				PluginManifest::ACTIVATION_REQUIRED === $manifest->activationMode ||
				(($includeOptIn || $autoIncludeOptIn) && $isTrustedOptIn) ||
				[] !== $this->getActiveSites($slug) ||
				($isAppScoped && [] !== $this->getActiveApplications($slug));
			if (!$isActive) {
				continue;
			}
			$active[$slug] = ['manifest' => $manifest, 'source' => $source];
		}

		return $active;
	}

	private function shouldAutoIncludeOptInPackages(): bool
	{
		return in_array($this->environment, ['dev', 'local'], true);
	}

	/**
	 * Plugins installed on disk (built-in plugins under `plugins/` plus
	 * store/manual plugins under `cms/extensions/installed/`).
	 *
	 * @return array<string,array{manifest: PluginManifest, path: string, installInfo: ?PluginInstallInfo, builtIn?: bool}>
	 */
	public function getInstalled(): array
	{
		if (null !== $this->installedCache) {
			return $this->installedCache;
		}

		$installed = [];
		foreach ($this->loader->discoverBundled() as $bundled) {
			$manifest = $bundled['manifest'];
			$installed[$manifest->slug] = [
				'manifest' => $manifest,
				'path' => $bundled['path'],
				'installInfo' => $bundled['installInfo'],
				'builtIn' => true,
			];
		}

		$installedPath = $this->loader->getInstalledPath();
		if (!is_dir($installedPath)) {
			return $this->installedCache = $installed;
		}

		$entries = scandir($installedPath);
		if (false === $entries) {
			return $this->installedCache = $installed;
		}

		foreach ($entries as $entry) {
			if ('.' === $entry || '..' === $entry) {
				continue;
			}

			$path = $installedPath.'/'.$entry;
			if (!is_dir($path) || !is_file($path.'/'.PluginManifest::FILENAME)) {
				continue;
			}

			try {
				$manifest = PluginManifest::fromFile($path.'/'.PluginManifest::FILENAME);
			} catch (\Throwable) {
				continue;
			}

			// Built-ins take precedence if a colliding directory exists on disk.
			if (isset($installed[$manifest->slug])) {
				continue;
			}

			$installed[$manifest->slug] = [
				'manifest' => $manifest,
				'path' => $path,
				'installInfo' => PluginInstallInfo::fromDirectory($path) ?? PluginInstallInfo::manual($manifest),
				'builtIn' => false,
			];
		}

		return $this->installedCache = $installed;
	}

	public function isBuiltIn(string $slug): bool
	{
		$installed = $this->getInstalled();

		return isset($installed[$slug]) && true === ($installed[$slug]['builtIn'] ?? false);
	}

	public function isInstalled(string $slug): bool
	{
		return isset($this->getInstalled()[$slug]);
	}

	private function invalidateInstalledCache(): void
	{
		$this->installedCache = null;
	}

	/**
	 * Extract and validate a downloaded package into a temporary staging directory.
	 * Callers are responsible for unregistering the autoloader and deleting the directory.
	 *
	 * @return array{0: string, 1: PluginManifest}
	 */
	public function extractAndValidatePackage(PluginPackage $package): array
	{
		return $this->extractPackage($package);
	}

	/**
	 * Extract and statically validate an untrusted external plugin package
	 * without registering an autoloader or executing any plugin PHP code.
	 *
	 * @return array{0: string, 1: PluginManifest}
	 */
	public function extractAndValidatePackageStatically(PluginPackage $package): array
	{
		if (1 !== preg_match(PluginManifest::SLUG_PATTERN, $package->slug)) {
			throw new SecurityViolationException(sprintf('Invalid plugin slug "%s".', $package->slug));
		}
		if (!is_file($package->filePath)) {
			throw new PluginNotFoundException(sprintf('Plugin package file "%s" does not exist.', $package->filePath));
		}

		$this->ensureDirectory($this->loader->getCachePath());
		$temp = $this->loader->getCachePath().'/extract-'.$package->slug.'-'.bin2hex(random_bytes(6));
		$this->ensureDirectory($temp);

		try {
			$this->extractZip($package->filePath, $temp);

			$manifest = PluginManifest::fromFile($temp.'/'.PluginManifest::FILENAME);
			$this->validator->validateManifest($manifest, $package->source->isTrusted());
			$this->validator->validateComposerRequire($manifest, $package->source);
			$this->validator->validateNpmRequire($manifest, $package->source);
			$this->validator->validateBundleClassStatically($manifest, $temp);
		} catch (\Throwable $exception) {
			$this->deleteDirectory($temp);
			throw $exception;
		}

		return [$temp, $manifest];
	}

	/**
	 * Install a package and optionally activate it, rolling back all changes
	 * (files, symlink, site/app configs, newly executed migrations, and packages)
	 * if any post-install step or the Symfony container rebuild fails.
	 *
	 * @param list<string>|null $siteIds null means all sites when activation is requested
	 *
	 * @return array{manifest: PluginManifest, activatedSites: ?int, conflicts: list<array{site: string, plugin: string, action: string}>, categoryWarnings: list<array{plugin: string, pluginName: string, category: string, candidateRole: string, existingRole: string}>}
	 */
	public function installAndActivate(
		PluginPackage $package,
		bool $activate = true,
		?array $siteIds = null,
		bool $overrideConflicts = false,
	): array {
		return $this->withLifecycleLock(function () use ($package, $activate, $siteIds, $overrideConflicts): array {
			$this->invalidateInstalledCache();
			if ($this->isInstalled($package->slug)) {
				throw new PluginException(sprintf('Plugin "%s" is already installed. Use update instead.', $package->slug));
			}

			$manifest = $this->installPackage($package, $activate, $siteIds, $overrideConflicts);
			$categoryWarnings = $this->getSecondaryCategoryWarnings($manifest);
			$slug = $manifest->slug;
			$target = $this->loader->getInstalledPath().'/'.$slug;

			if (!$activate) {
				$this->rebuilder->flush();
				if ($this->didRebuildFail()) {
					$rebuildError = $this->rebuilder->getLastError();
					$this->rollbackFreshInstall($manifest, $target, [], [], [], [], false, false);
					$recoveryOk = $this->rebuilder->rebuild();
					$this->recordRollbackAudit($slug, 'install', $rebuildError, [], [], $recoveryOk);
					$this->lifecycle->packageMutated(new PluginPackageMutatedEvent($slug, 'rollback', null, $target));

					throw new PluginContainerRebuildException($slug, 'install', $rebuildError, true, $recoveryOk);
				}

				$this->lifecycle->packageMutated(new PluginPackageMutatedEvent($slug, 'install', $manifest->version, $target));

				return ['manifest' => $manifest, 'activatedSites' => null, 'conflicts' => [], 'categoryWarnings' => $categoryWarnings];
			}

			$siteSnapshots = [];
			$appSnapshots = [];
			$executedMigrations = [];
			$packagesMutated = false;

			try {
				$sites = null === $siteIds ? $this->getSites() : $this->resolveSites($siteIds);
				$sitesToEnable = $this->sitesNeedingActivation($manifest, $sites);
				foreach ($sitesToEnable as $site) {
					$siteSnapshots[] = ['site' => $site, 'config' => clone $site->getConfiguration()];
				}
				if (in_array($manifest->scope, [PluginManifest::SCOPE_APPLICATION, PluginManifest::SCOPE_BOTH], true)) {
					foreach ($this->getApplications() as $app) {
						$appSnapshots[] = ['app' => $app, 'config' => clone $app->getConfiguration()];
					}
				}

				$this->assertStateAllowed($manifest);
				$this->assertDependenciesActiveForSites($manifest, $sitesToEnable);
				$targetSiteIds = array_map(static fn (Site $site): string => (string) $site->getId(), $sitesToEnable);
				$conflicts = $this->getActivationConflicts($manifest, $siteIds);
				$this->assertCanActivateForSites($manifest, $targetSiteIds, $overrideConflicts);

				if ([] !== $sitesToEnable || in_array($manifest->scope, [PluginManifest::SCOPE_APPLICATION, PluginManifest::SCOPE_BOTH], true)) {
					if ([] !== $manifest->composerRequire || [] !== $manifest->npmRequire) {
						$syncResult = $this->syncPluginPackages(extraActiveSlugs: [$slug]);
						$packagesMutated = ($syncResult['composer']?->didMutate() ?? false) || ($syncResult['npm']?->didMutate() ?? false);
					}
					if (null !== $this->migrationManager) {
						$migrationResult = $this->migrationManager->migrateUp($manifest, $target, isAuto: true);
						$executedMigrations = $migrationResult->executedVersions;
					}
				}

				$count = 0;
				foreach ($sitesToEnable as $site) {
					if ($this->activateForSiteUnchecked($manifest, $site, syncAndMigrate: false)) {
						++$count;
					}
				}
				if (in_array($manifest->scope, [PluginManifest::SCOPE_APPLICATION, PluginManifest::SCOPE_BOTH], true)) {
					$appCount = $this->activateForApplications($manifest);
					if (PluginManifest::SCOPE_APPLICATION === $manifest->scope) {
						$count = max($count, $appCount);
					}
				}

				$this->entityManager->flush();
				$this->syncDiscriminators($manifest);
				$this->syncSymlink($slug);
				$this->rebuilder->schedule();
				$this->rebuilder->flush();

				if ($this->didRebuildFail()) {
					$rebuildError = $this->rebuilder->getLastError();
					$revertedMigrations = $this->rollbackFreshInstall(
						$manifest,
						$target,
						$siteSnapshots,
						$appSnapshots,
						$executedMigrations,
						[],
						$packagesMutated,
						false,
					);
					$unrevertedMigrations = array_values(array_diff($executedMigrations, $revertedMigrations));
					$recoveryOk = $this->rebuilder->rebuild();
					$this->recordRollbackAudit($slug, 'install', $rebuildError, $revertedMigrations, $unrevertedMigrations, $recoveryOk);
					$this->lifecycle->packageMutated(new PluginPackageMutatedEvent($slug, 'rollback', null, $target));

					throw new PluginContainerRebuildException($slug, 'install', $rebuildError, true, $recoveryOk, $revertedMigrations, $unrevertedMigrations);
				}

				$this->lifecycle->packageMutated(new PluginPackageMutatedEvent($slug, 'install', $manifest->version, $target));

				return ['manifest' => $manifest, 'activatedSites' => $count, 'conflicts' => $conflicts, 'categoryWarnings' => $categoryWarnings];
			} catch (PluginContainerRebuildException $exception) {
				throw $exception;
			} catch (\Throwable $exception) {
				$revertedMigrations = $this->rollbackFreshInstall(
					$manifest,
					$target,
					$siteSnapshots,
					$appSnapshots,
					$executedMigrations,
					[],
					$packagesMutated,
					false,
				);
				$unrevertedMigrations = array_values(array_diff($executedMigrations, $revertedMigrations));
				$this->recordRollbackAudit($slug, 'install', $exception->getMessage(), $revertedMigrations, $unrevertedMigrations, true);

				throw $exception;
			}
		});
	}

	/**
	 * Install a downloaded package onto disk.
	 *
	 * @param list<string>|null $siteIds null means all sites when activation is requested
	 *
	 * @return PluginManifest the installed plugin's manifest
	 *
	 * @throws PluginException
	 */
	public function installPackage(PluginPackage $package, bool $activate = false, ?array $siteIds = null, bool $overrideConflicts = false): PluginManifest
	{
		return $this->withLifecycleLock(function () use ($package, $activate, $siteIds, $overrideConflicts): PluginManifest {
			$this->invalidateInstalledCache();
			[$temp, $manifest] = $this->extractPackage($package);

			try {
				if ($manifest->slug !== $package->slug) {
					throw new PluginException(sprintf('Package slug "%s" does not match manifest slug "%s".', $package->slug, $manifest->slug));
				}
				if ($this->isBuiltIn($manifest->slug)) {
					throw new PluginException(sprintf('Built-in plugin "%s" is managed with the application and cannot be installed from the store.', $manifest->slug));
				}
				$this->assertNoPrimaryCategoryConflict($manifest);
				$secondaryWarnings = $this->getSecondaryCategoryWarnings($manifest);
				if ([] !== $secondaryWarnings) {
					$this->logger?->warning('Installing plugin "{slug}" with secondary category overlaps.', [
						'slug' => $manifest->slug,
						'primaryCategory' => $manifest->primaryCategory,
						'overlaps' => $secondaryWarnings,
					]);
				}
				$activeSiteIds = $activate ? [] : array_map(
					static fn (Site $site): string => (string) $site->getId(),
					$this->getActiveSites($manifest->slug),
				);
				$sitesToCheck = $activate ? $siteIds : $activeSiteIds;
				if ($activate || [] !== $activeSiteIds) {
					$this->assertCanActivateForSites($manifest, $sitesToCheck, $overrideConflicts, false);
				}

				$this->assertStateAllowed($manifest, $package);
				$this->validateDependenciesFor($manifest, $package->slug);

				$target = $this->loader->getInstalledPath().'/'.$manifest->slug;
				$this->ensureDirectory($this->loader->getInstalledPath());
				if (is_dir($target)) {
					$this->deleteDirectory($target);
				}
				$this->moveDirectory($temp, $target);

				PluginInstallInfo::fromArray($package->toInstallInfoArray())->writeTo($target);

				$this->registry->add($manifest);
				PluginAutoloader::registerPlugin($manifest, $target);

				$this->lifecycle->install($this->contextFor($manifest, null, $package), $this->createBundle($manifest, $target));
				$this->recordInstall($manifest, $package);
				$this->syncDiscriminators($manifest);
			} finally {
				if (is_dir($temp)) {
					$this->deleteDirectory($temp);
				}
			}

			$this->invalidateInstalledCache();
			$this->rebuilder->schedule();

			return $manifest;
		});
	}

	/**
	 * Enable a plugin for every site.
	 *
	 * @return int the number of sites the plugin was actually activated for
	 */
	public function activateForAllSites(string $slug, bool $overrideConflicts = false): int
	{
		$manifest = $this->requireInstalled($slug);
		$this->assertStateAllowed($manifest);
		$this->assertNoPrimaryCategoryConflict($manifest);
		$sites = $this->getSites();
		$sitesToEnable = $this->sitesNeedingActivation($manifest, $sites);
		$this->assertDependenciesActiveForSites($manifest, $sitesToEnable);
		$siteIds = array_map(static fn (Site $site): string => (string) $site->getId(), $sitesToEnable);
		$this->assertCanActivateForSites($manifest, $siteIds, $overrideConflicts);

		$siteSnapshots = [];
		foreach ($sitesToEnable as $site) {
			$siteSnapshots[] = ['site' => $site, 'config' => clone $site->getConfiguration()];
		}
		$appSnapshots = [];
		if (PluginManifest::SCOPE_APPLICATION === $manifest->scope) {
			foreach ($this->getApplications() as $app) {
				$appSnapshots[] = ['app' => $app, 'config' => clone $app->getConfiguration()];
			}
		}

		$executedMigrations = [];
		$packagesMutated = false;
		if ([] !== $sitesToEnable || PluginManifest::SCOPE_APPLICATION === $manifest->scope) {
			if ([] !== $manifest->composerRequire || [] !== $manifest->npmRequire) {
				$syncResult = $this->syncPluginPackages(extraActiveSlugs: [$slug]);
				$packagesMutated = ($syncResult['composer']?->didMutate() ?? false) || ($syncResult['npm']?->didMutate() ?? false);
			}
			if (null !== $this->migrationManager) {
				$installed = $this->getInstalled();
				if (isset($installed[$slug])) {
					$migrationResult = $this->migrationManager->migrateUp($manifest, $installed[$slug]['path'], isAuto: true);
					$executedMigrations = $migrationResult->executedVersions;
				}
			}
		}

		$count = 0;
		foreach ($sitesToEnable as $site) {
			if ($this->activateForSiteUnchecked($manifest, $site, syncAndMigrate: false)) {
				++$count;
			}
		}

		if (PluginManifest::SCOPE_APPLICATION === $manifest->scope) {
			$appCount = $this->activateForApplications($manifest);
			$count = max($count, $appCount);
		}

		$this->entityManager->flush();
		$this->syncDiscriminators($manifest);
		if (!$this->isBuiltIn($slug) || [] !== $manifest->composerRequire) {
			if (!$this->isBuiltIn($slug)) {
				$this->syncSymlink($slug);
			}
			$this->rebuilder->schedule();
			$this->rebuilder->flush();

			if ($this->didRebuildFail()) {
				$rebuildError = $this->rebuilder->getLastError();
				$this->restoreSnapshots($siteSnapshots, $appSnapshots);
				if (!$this->isBuiltIn($slug)) {
					$this->syncSymlink($slug);
				}
				if ($packagesMutated) {
					$this->syncPluginPackages();
				}
				$recoveryOk = $this->rebuilder->rebuild();
				$this->recordRollbackAudit($slug, 'enable', $rebuildError, [], $executedMigrations, $recoveryOk);

				throw new PluginContainerRebuildException($slug, 'enable', $rebuildError, true, $recoveryOk, [], $executedMigrations);
			}
		}

		return $count;
	}

	/**
	 * Enable a plugin for a specific set of sites.
	 *
	 * @param list<string> $siteIds
	 *
	 * @return int the number of sites the plugin was actually activated for
	 */
	public function activateForSites(string $slug, array $siteIds, bool $overrideConflicts = false): int
	{
		$manifest = $this->requireInstalled($slug);
		$this->assertStateAllowed($manifest);
		$this->assertNoPrimaryCategoryConflict($manifest);
		$sites = $this->resolveSites($siteIds);
		$sitesToEnable = $this->sitesNeedingActivation($manifest, $sites);
		$this->assertDependenciesActiveForSites($manifest, $sitesToEnable);
		$targetSiteIds = array_map(static fn (Site $site): string => (string) $site->getId(), $sitesToEnable);
		$this->assertCanActivateForSites($manifest, $targetSiteIds, $overrideConflicts);

		$siteSnapshots = [];
		foreach ($sitesToEnable as $site) {
			$siteSnapshots[] = ['site' => $site, 'config' => clone $site->getConfiguration()];
		}
		$appSnapshots = [];
		if (PluginManifest::SCOPE_APPLICATION === $manifest->scope) {
			foreach ($this->getApplications() as $app) {
				$appSnapshots[] = ['app' => $app, 'config' => clone $app->getConfiguration()];
			}
		}

		$executedMigrations = [];
		$packagesMutated = false;
		if ([] !== $sitesToEnable || PluginManifest::SCOPE_APPLICATION === $manifest->scope) {
			if ([] !== $manifest->composerRequire || [] !== $manifest->npmRequire) {
				$syncResult = $this->syncPluginPackages(extraActiveSlugs: [$slug]);
				$packagesMutated = ($syncResult['composer']?->didMutate() ?? false) || ($syncResult['npm']?->didMutate() ?? false);
			}
			if (null !== $this->migrationManager) {
				$installed = $this->getInstalled();
				if (isset($installed[$slug])) {
					$migrationResult = $this->migrationManager->migrateUp($manifest, $installed[$slug]['path'], isAuto: true);
					$executedMigrations = $migrationResult->executedVersions;
				}
			}
		}

		$count = 0;
		foreach ($sitesToEnable as $site) {
			if ($this->activateForSiteUnchecked($manifest, $site, syncAndMigrate: false)) {
				++$count;
			}
		}

		if (PluginManifest::SCOPE_APPLICATION === $manifest->scope) {
			$appCount = $this->activateForApplications($manifest);
			$count = max($count, $appCount);
		}

		$this->entityManager->flush();
		$this->syncDiscriminators($manifest);
		if (!$this->isBuiltIn($slug) || [] !== $manifest->composerRequire) {
			if (!$this->isBuiltIn($slug)) {
				$this->syncSymlink($slug);
			}
			$this->rebuilder->schedule();
			$this->rebuilder->flush();

			if ($this->didRebuildFail()) {
				$rebuildError = $this->rebuilder->getLastError();
				$this->restoreSnapshots($siteSnapshots, $appSnapshots);
				if (!$this->isBuiltIn($slug)) {
					$this->syncSymlink($slug);
				}
				if ($packagesMutated) {
					$this->syncPluginPackages();
				}
				$recoveryOk = $this->rebuilder->rebuild();
				$this->recordRollbackAudit($slug, 'enable', $rebuildError, [], $executedMigrations, $recoveryOk);

				throw new PluginContainerRebuildException($slug, 'enable', $rebuildError, true, $recoveryOk, [], $executedMigrations);
			}
		}

		return $count;
	}

	/**
	 * Enable a plugin for a single site.
	 *
	 * @return bool true when the plugin was newly activated, false when it was
	 *              already active
	 */
	public function activateForSite(string $slug, string $siteId, bool $overrideConflicts = false): bool
	{
		$manifest = $this->requireInstalled($slug);
		$this->assertStateAllowed($manifest);
		$this->assertNoPrimaryCategoryConflict($manifest);

		$site = $this->findSite($siteId);
		if ($this->isManifestActiveOnConfiguration($manifest, $site->getConfiguration())) {
			return false;
		}
		$this->assertDependenciesActiveForSites($manifest, [$site]);
		$this->assertCanActivateForSites($manifest, [$siteId], $overrideConflicts);

		return $this->activateForSiteUnchecked($manifest, $site);
	}

	private function activateForSiteUnchecked(PluginManifest $manifest, Site $site, bool $syncAndMigrate = true): bool
	{
		$slug = $manifest->slug;
		$siteId = (string) $site->getId();
		$configuration = $site->getConfiguration();
		if ($this->isManifestActiveOnConfiguration($manifest, $configuration)) {
			return false;
		}

		if ($syncAndMigrate) {
			if ([] !== $manifest->composerRequire || [] !== $manifest->npmRequire) {
				$this->syncPluginPackages(extraActiveSlugs: [$slug]);
			}
			if (null !== $this->migrationManager) {
				$installed = $this->getInstalled();
				if (isset($installed[$slug])) {
					$this->migrationManager->migrateUp($manifest, $installed[$slug]['path'], isAuto: true);
				}
			}
		}

		$defaultActive = $this->isDefaultActiveManifest($manifest);
		if ($defaultActive) {
			$configuration->enablePlugin($slug, true);
		} else {
			$configuration->enablePlugin($slug);
		}
		$site->setConfiguration($configuration);

		$this->lifecycle->activate($this->contextFor($manifest, $siteId), $this->createBundleFromInstalled($slug));

		return true;
	}

	/**
	 * Enable a plugin for a site, or all sites when $siteId is null.
	 */
	public function activate(string $slug, ?string $siteId = null, bool $overrideConflicts = false): int
	{
		if (null === $siteId) {
			return $this->activateForAllSites($slug, $overrideConflicts);
		}

		return $this->activateForSites($slug, [$siteId], $overrideConflicts);
	}

	/**
	 * Disable a plugin for every site.
	 *
	 * @return int the number of sites the plugin was actually deactivated for
	 */
	public function disableForAllSites(string $slug): int
	{
		$manifest = $this->requireInstalled($slug);
		$this->assertDisableAllowed($manifest);

		$activeSites = $this->getActiveSites($slug);
		foreach ($activeSites as $site) {
			$this->assertNoActiveDependentsForSite($slug, $site);
		}

		$count = 0;
		foreach ($activeSites as $site) {
			if ($this->disableForSite($slug, (string) $site->getId())) {
				++$count;
			}
		}

		if (in_array($manifest->scope, [PluginManifest::SCOPE_APPLICATION, PluginManifest::SCOPE_BOTH], true)) {
			$appCount = $this->disableForApplications($manifest);
			if (PluginManifest::SCOPE_APPLICATION === $manifest->scope) {
				$count = max($count, $appCount);
			}
		}

		$this->entityManager->flush();
		if ([] !== $manifest->composerRequire || [] !== $manifest->npmRequire) {
			$this->syncPluginPackages();
		}
		$this->syncDiscriminatorsForSlug($slug);
		if (!$this->isBuiltIn($slug) || [] !== $manifest->composerRequire) {
			if (!$this->isBuiltIn($slug)) {
				$this->syncSymlink($slug);
			}
			$this->rebuilder->schedule();
			$this->rebuilder->flush();
		}

		return $count;
	}

	/**
	 * Disable a plugin for a specific set of sites.
	 *
	 * @param list<string> $siteIds
	 *
	 * @return int the number of sites the plugin was actually deactivated for
	 */
	public function disableForSites(string $slug, array $siteIds): int
	{
		$manifest = $this->requireInstalled($slug);
		$this->assertDisableAllowed($manifest);

		$resolvedSites = $this->resolveSites($siteIds);
		foreach ($resolvedSites as $site) {
			if ($this->isManifestActiveOnConfiguration($manifest, $site->getConfiguration())) {
				$this->assertNoActiveDependentsForSite($slug, $site);
			}
		}

		$count = 0;
		foreach ($siteIds as $siteId) {
			if ($this->disableForSite($slug, $siteId)) {
				++$count;
			}
		}

		if (PluginManifest::SCOPE_APPLICATION === $manifest->scope) {
			$appCount = $this->disableForApplications($manifest);
			$count = max($count, $appCount);
		}

		$this->entityManager->flush();
		if ([] !== $manifest->composerRequire || [] !== $manifest->npmRequire) {
			$this->syncPluginPackages();
		}
		$this->syncDiscriminatorsForSlug($slug);
		if (!$this->isBuiltIn($slug) || [] !== $manifest->composerRequire) {
			if (!$this->isBuiltIn($slug)) {
				$this->syncSymlink($slug);
			}
			$this->rebuilder->schedule();
			$this->rebuilder->flush();
		}

		return $count;
	}

	/**
	 * Disable a plugin for a single site.
	 *
	 * @return bool true when the plugin was actually deactivated, false when it
	 *              was not active
	 */
	public function disableForSite(string $slug, string $siteId): bool
	{
		$manifest = $this->requireInstalled($slug);
		$this->assertDisableAllowed($manifest);

		$site = $this->findSite($siteId);
		$configuration = $site->getConfiguration();
		if (!$this->isManifestActiveOnConfiguration($manifest, $configuration)) {
			return false;
		}
		$this->assertNoActiveDependentsForSite($slug, $site);

		$configuration->disablePlugin($slug, $this->isDefaultActiveManifest($manifest));
		$site->setConfiguration($configuration);

		$this->lifecycle->deactivate($this->contextFor($manifest, $siteId), $this->createBundleFromInstalled($slug));

		if ([] !== $manifest->composerRequire || [] !== $manifest->npmRequire) {
			$this->syncPluginPackages();
		}

		return true;
	}

	public function disable(string $slug, ?string $siteId = null): int
	{
		if (null === $siteId) {
			return $this->disableForAllSites($slug);
		}

		return $this->disableForSites($slug, [$siteId]);
	}

	/**
	 * Upgrade an installed plugin to a new package, firing UPDATE once per active
	 * site.
	 */
	public function updatePackage(PluginPackage $package, bool $overrideConflicts = false): PluginManifest
	{
		$installed = $this->getInstalled();
		if (!isset($installed[$package->slug])) {
			throw new PluginNotFoundException(sprintf('Plugin "%s" is not installed.', $package->slug));
		}
		if (true === ($installed[$package->slug]['builtIn'] ?? false)) {
			throw new PluginException(sprintf('Built-in plugin "%s" is managed with the application and cannot be updated from the store.', $package->slug));
		}

		$previousManifest = $installed[$package->slug]['manifest'];
		$previousInstallInfo = $installed[$package->slug]['installInfo'];
		$fromVersion = $previousManifest->version;
		$activeSiteIds = array_map(
			static fn (Site $site): string => (string) $site->getId(),
			$this->getActiveSites($package->slug),
		);

		[$temp, $manifest] = $this->extractPackage($package);
		$backupDir = null;
		$executedMigrations = [];
		$packagesMutated = false;

		try {
			if ($manifest->slug !== $package->slug) {
				throw new PluginException(sprintf('Package slug "%s" does not match manifest slug "%s".', $package->slug, $manifest->slug));
			}
			if ($this->isBuiltIn($manifest->slug)) {
				throw new PluginException(sprintf('Built-in plugin "%s" is managed with the application and cannot be installed from the store.', $manifest->slug));
			}
			$this->assertNoPrimaryCategoryConflict($manifest);
			$secondaryWarnings = $this->getSecondaryCategoryWarnings($manifest);
			if ([] !== $secondaryWarnings) {
				$this->logger?->warning('Updating plugin "{slug}" with secondary category overlaps.', [
					'slug' => $manifest->slug,
					'primaryCategory' => $manifest->primaryCategory,
					'overlaps' => $secondaryWarnings,
				]);
			}

			$this->assertStateAllowed($manifest, $package);
			$this->validateDependenciesFor($manifest, $package->slug);
			$this->assertCanActivateForSites($manifest, $activeSiteIds, $overrideConflicts, false);

			$target = $this->loader->getInstalledPath().'/'.$manifest->slug;
			$this->ensureDirectory($this->loader->getInstalledPath());
			if (is_dir($target)) {
				$this->ensureDirectory($this->loader->getCachePath());
				$backupDir = $this->loader->getCachePath().'/rollback-'.$manifest->slug.'-'.bin2hex(random_bytes(6));
				$this->moveDirectory($target, $backupDir);
			}
			$this->moveDirectory($temp, $target);

			try {
				PluginInstallInfo::fromArray($package->toInstallInfoArray())->writeTo($target);

				$this->registry->add($manifest);
				PluginAutoloader::registerPlugin($manifest, $target);

				$isAppScoped = in_array($manifest->scope, [PluginManifest::SCOPE_APPLICATION, PluginManifest::SCOPE_BOTH], true);
				if ([] !== $activeSiteIds || ($isAppScoped && [] !== $this->getActiveApplications($manifest->slug))) {
					if ([] !== $manifest->composerRequire || [] !== $manifest->npmRequire) {
						$syncResult = $this->syncPluginPackages(extraActiveSlugs: [$manifest->slug]);
						$packagesMutated = ($syncResult['composer']?->didMutate() ?? false) || ($syncResult['npm']?->didMutate() ?? false);
					}
					if (null !== $this->migrationManager) {
						$migrationResult = $this->migrationManager->migrateUp($manifest, $target, isAuto: true);
						$executedMigrations = $migrationResult->executedVersions;
					}
				}

				if ([] === $activeSiteIds) {
					$this->auditRecorder?->record(
						summary: sprintf('Updated inactive plugin "%s" from %s to %s', $manifest->slug, $fromVersion, $manifest->version),
						action: 'installed_plugin',
						objectType: 'plugin',
						details: ['slug' => $manifest->slug, 'fromVersion' => $fromVersion, 'toVersion' => $manifest->version],
					);
				} else {
					foreach ($activeSiteIds as $siteId) {
						$this->lifecycle->update(
							$this->contextFor($manifest, $siteId, $package),
							$fromVersion,
							$this->createBundle($manifest, $target),
						);
					}
				}

				$this->recordInstall($manifest, $package);
				$this->syncDiscriminators($manifest);

				$this->invalidateInstalledCache();
				$this->syncSymlink($manifest->slug);
				$this->rebuilder->schedule();
				$this->rebuilder->flush();

				if ($this->didRebuildFail()) {
					$rebuildError = $this->rebuilder->getLastError();
					$this->restoreUpdatedPlugin($target, $backupDir, $previousManifest, $previousInstallInfo, $packagesMutated);
					$backupDir = null;
					$recoveryOk = $this->rebuilder->rebuild();
					$this->recordRollbackAudit($manifest->slug, 'update', $rebuildError, [], $executedMigrations, $recoveryOk);
					$this->lifecycle->packageMutated(new PluginPackageMutatedEvent($manifest->slug, 'rollback', $previousManifest->version, $target));

					throw new PluginContainerRebuildException($manifest->slug, 'update', $rebuildError, true, $recoveryOk, [], $executedMigrations);
				}

				$this->lifecycle->packageMutated(new PluginPackageMutatedEvent($manifest->slug, 'update', $manifest->version, $target));
			} catch (PluginContainerRebuildException $exception) {
				throw $exception;
			} catch (\Throwable $exception) {
				$this->restoreUpdatedPlugin($target, $backupDir, $previousManifest, $previousInstallInfo, $packagesMutated);
				$backupDir = null;
				$this->recordRollbackAudit($manifest->slug, 'update', $exception->getMessage(), [], $executedMigrations, true);

				throw $exception;
			}
		} finally {
			if (is_dir($temp)) {
				$this->deleteDirectory($temp);
			}
			if (null !== $backupDir && is_dir($backupDir)) {
				$this->deleteDirectory($backupDir);
			}
		}

		return $manifest;
	}

	/**
	 * Remove a plugin entirely: disable for all sites, fire UNINSTALL, optionally
	 * purge database tables via down() migrations, and delete the package.
	 */
	public function remove(string $slug, bool $purgeData = false): void
	{
		$manifest = $this->requireInstalled($slug);
		if ($this->isBuiltIn($slug)) {
			throw new PluginException(sprintf('Built-in plugin "%s" is managed with the application and cannot be removed.', $slug));
		}
		$this->assertDisableAllowed($manifest);

		$activeSites = $this->getActiveSites($slug);
		foreach ($activeSites as $site) {
			$this->assertNoActiveDependentsForSite($slug, $site);
		}
		if (in_array($manifest->scope, [PluginManifest::SCOPE_APPLICATION, PluginManifest::SCOPE_BOTH], true)) {
			foreach ($this->getActiveApplications($slug) as $application) {
				$this->assertNoActiveDependentsForApplication($slug, $application);
			}
		}

		foreach ($activeSites as $site) {
			$siteId = (string) $site->getId();
			$configuration = $site->getConfiguration();
			$configuration->disablePlugin($slug, $this->isDefaultActiveManifest($manifest));
			$site->setConfiguration($configuration);
			$this->entityManager->flush();

			$this->lifecycle->uninstall($this->contextFor($manifest, $siteId), $this->createBundleFromInstalled($slug));
		}

		if (in_array($manifest->scope, [PluginManifest::SCOPE_APPLICATION, PluginManifest::SCOPE_BOTH], true)) {
			$this->disableForApplications($manifest);
			$this->entityManager->flush();
		}

		$target = $this->loader->getInstalledPath().'/'.$slug;
		if ($purgeData && null !== $this->migrationManager && is_dir($target)) {
			$this->migrationManager->migrateDown($manifest, $target);
		}

		$linkPath = $this->loader->getActivePath().'/'.$slug;
		if (is_link($linkPath)) {
			unlink($linkPath);
		}

		if (is_dir($target)) {
			$this->deleteDirectory($target);
		}

		$this->invalidateInstalledCache();
		if ([] !== $manifest->composerRequire || [] !== $manifest->npmRequire) {
			$this->syncPluginPackages();
		}
		$this->recordRemove($slug);
		$this->cleanupExternalSource($slug);
		$this->rebuilder->schedule();
		$this->rebuilder->flush();
		$this->lifecycle->packageMutated(new PluginPackageMutatedEvent($slug, 'remove', null, $target));
	}

	/**
	 * Sites that currently have the plugin active.
	 *
	 * @return list<Site>
	 */
	public function getActiveSites(string $slug): array
	{
		$installed = $this->getInstalled();
		$manifest = $installed[$slug]['manifest'] ?? null;
		$active = [];
		foreach ($this->getSites() as $site) {
			$configuration = $site->getConfiguration();
			$isActive = null !== $manifest ?
				$this->isManifestActiveOnConfiguration($manifest, $configuration) :
				$configuration->isPluginActive($slug);
			if ($isActive) {
				$active[] = $site;
			}
		}

		return $active;
	}

	/**
	 * @return list<Site>
	 */
	public function getSites(): array
	{
		// Use the entity manager directly rather than the Site repository: the
		// repository depends on SiteRegistry, which requires an HTTP request and
		// is therefore unavailable in CLI/worker contexts.
		$qb = new OrmQueryBuilder($this->entityManager);
		/** @var list<Site> $sites */
		$sites = $qb->select('s')->
			from(Site::class, 's')->
			getQuery()->
			getResult();

		return $sites;
	}

	/**
	 * @return list<Application>
	 */
	private function getApplications(): array
	{
		try {
			$qb = new OrmQueryBuilder($this->entityManager);
			$applications = $qb->select('a')->
				from(Application::class, 'a')->
				getQuery()->
				getResult();

			return is_array($applications) ? array_values(array_filter(
				$applications,
				static fn (mixed $item): bool => $item instanceof Application,
			)) : [];
		} catch (\Throwable) {
			return [];
		}
	}

	/**
	 * Applications that currently have the plugin active.
	 *
	 * @return list<Application>
	 */
	public function getActiveApplications(string $slug): array
	{
		$installed = $this->getInstalled();
		if (!isset($installed[$slug])) {
			return [];
		}
		$manifest = $installed[$slug]['manifest'];
		$active = [];
		foreach ($this->getApplications() as $application) {
			if ($this->isManifestActiveOnConfiguration($manifest, $application->getConfiguration())) {
				$active[] = $application;
			}
		}

		return $active;
	}

	private function activateForApplications(PluginManifest $manifest): int
	{
		$slug = $manifest->slug;
		$defaultActive = $this->isDefaultActiveManifest($manifest);
		$count = 0;

		foreach ($this->getApplications() as $application) {
			$configuration = $application->getConfiguration();
			if ($this->isManifestActiveOnConfiguration($manifest, $configuration)) {
				continue;
			}
			$this->assertDependenciesActiveForApplication($manifest, $application);

			$configuration->enablePlugin($slug, $defaultActive);
			$application->setConfiguration($configuration);
			++$count;
		}

		return $count;
	}

	private function disableForApplications(PluginManifest $manifest): int
	{
		$slug = $manifest->slug;
		$defaultActive = $this->isDefaultActiveManifest($manifest);
		$count = 0;

		foreach ($this->getApplications() as $application) {
			$configuration = $application->getConfiguration();
			if (!$this->isManifestActiveOnConfiguration($manifest, $configuration)) {
				continue;
			}
			$this->assertNoActiveDependentsForApplication($slug, $application);

			$configuration->disablePlugin($slug, $defaultActive);
			$application->setConfiguration($configuration);
			++$count;
		}

		return $count;
	}

	/**
	 * @param list<Site> $sites
	 */
	private function assertDependenciesActiveForSites(PluginManifest $manifest, array $sites): void
	{
		if ([] === $manifest->dependencies || [] === $sites) {
			return;
		}

		$installed = $this->getInstalled();
		$missing = [];
		foreach (array_keys($manifest->dependencies) as $depSlug) {
			if (!isset($installed[$depSlug])) {
				$missing[] = $depSlug;
				continue;
			}
			$depManifest = $installed[$depSlug]['manifest'];
			if (PluginManifest::SCOPE_APPLICATION === $depManifest->scope) {
				if (!$this->isActiveOnAnyApplication($depSlug)) {
					$missing[] = $depSlug;
				}
				continue;
			}
			foreach ($sites as $site) {
				if (!$this->isManifestActiveOnConfiguration($depManifest, $site->getConfiguration())) {
					$missing[] = $depSlug;
					break;
				}
			}
		}

		if ([] !== $missing) {
			throw PluginDependencyException::missingOrInactiveDependencies($manifest->slug, array_values(array_unique($missing)));
		}
	}

	private function assertDependenciesActiveForApplication(PluginManifest $manifest, Application $application): void
	{
		if ([] === $manifest->dependencies) {
			return;
		}

		$installed = $this->getInstalled();
		$missing = [];
		foreach (array_keys($manifest->dependencies) as $depSlug) {
			if (!isset($installed[$depSlug])) {
				$missing[] = $depSlug;
				continue;
			}
			$depManifest = $installed[$depSlug]['manifest'];
			if (!$this->isManifestActiveOnConfiguration($depManifest, $application->getConfiguration())) {
				$missing[] = $depSlug;
			}
		}

		if ([] !== $missing) {
			throw PluginDependencyException::missingOrInactiveDependencies($manifest->slug, array_values(array_unique($missing)));
		}
	}

	private function assertNoActiveDependentsForSite(string $slug, Site $site): void
	{
		$dependents = [];
		foreach ($this->getInstalled() as $otherSlug => $plugin) {
			if ($otherSlug === $slug) {
				continue;
			}
			$otherManifest = $plugin['manifest'];
			if (!isset($otherManifest->dependencies[$slug])) {
				continue;
			}
			if ($this->isManifestActiveOnConfiguration($otherManifest, $site->getConfiguration())) {
				$dependents[] = $otherSlug;
			}
		}

		if ([] !== $dependents) {
			throw PluginDependencyException::activeDependents($slug, $dependents);
		}
	}

	private function assertNoActiveDependentsForApplication(string $slug, Application $application): void
	{
		$dependents = [];
		foreach ($this->getInstalled() as $otherSlug => $plugin) {
			if ($otherSlug === $slug) {
				continue;
			}
			$otherManifest = $plugin['manifest'];
			if (!isset($otherManifest->dependencies[$slug])) {
				continue;
			}
			if ($this->isManifestActiveOnConfiguration($otherManifest, $application->getConfiguration())) {
				$dependents[] = $otherSlug;
			} elseif (PluginManifest::SCOPE_APPLICATION !== $otherManifest->scope && [] !== $this->getActiveSites($otherSlug)) {
				$dependents[] = $otherSlug;
			}
		}

		if ([] !== $dependents) {
			throw PluginDependencyException::activeDependents($slug, $dependents);
		}
	}

	private function isActiveOnAnyApplication(string $slug): bool
	{
		$installed = $this->getInstalled();
		$manifest = $installed[$slug]['manifest'] ?? null;
		foreach ($this->getApplications() as $application) {
			$configuration = $application->getConfiguration();
			$isActive = null !== $manifest ?
				$this->isManifestActiveOnConfiguration($manifest, $configuration) :
				$configuration->isPluginActive($slug);
			if ($isActive) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Build a slug => active site ids map in a single pass over all sites.
	 *
	 * @param list<string>|null $slugs restrict the map to these slugs
	 *
	 * @return array<string,list<string>>
	 */
	public function getActiveSiteIdsByPlugin(?array $slugs = null): array
	{
		$installed = $this->getInstalled();
		$map = [];
		foreach ($this->getSites() as $site) {
			$siteId = (string) $site->getId();
			$configuration = $site->getConfiguration();
			$seen = [];
			foreach ($installed as $installedSlug => $plugin) {
				if (null !== $slugs && !in_array($installedSlug, $slugs, true)) {
					continue;
				}
				if ($this->isManifestActiveOnConfiguration($plugin['manifest'], $configuration)) {
					$map[$installedSlug][] = $siteId;
					$seen[$installedSlug] = true;
				}
			}
			foreach ($configuration->getActivePlugins() as $activeSlug) {
				if (isset($seen[$activeSlug]) || (null !== $slugs && !in_array($activeSlug, $slugs, true))) {
					continue;
				}
				$map[$activeSlug][] = $siteId;
			}
		}

		return $map;
	}

	public function getPrimaryCategoryConflict(PluginManifest $candidate): ?PluginCategoryOverlap
	{
		$installed = $this->getInstalled();
		$candidateBuiltIn = true === ($installed[$candidate->slug]['builtIn'] ?? false);
		$others = [];
		foreach ($installed as $slug => $plugin) {
			// Built-in plugins take precedence over inactive/manual directories in cms/extensions/installed/.
			if ($candidateBuiltIn && true !== ($plugin['builtIn'] ?? false)) {
				continue;
			}
			$others[$slug] = $plugin['manifest'];
		}

		return $this->categoryMatcher->findPrimaryConflict($candidate, $others);
	}

	/**
	 * Execute a plugin install/update operation under an exclusive filesystem lock
	 * to prevent concurrent TOCTOU races on primary-category uniqueness.
	 *
	 * @template T
	 *
	 * @param callable(): T $callback
	 *
	 * @return T
	 */
	private function withLifecycleLock(callable $callback): mixed
	{
		if ($this->lifecycleLockDepth > 0) {
			return $callback();
		}

		$cachePath = $this->loader->getCachePath();
		$this->ensureDirectory($cachePath);
		$lockPath = $cachePath.'/.plugin-lifecycle.lock';
		$handle = @fopen($lockPath, 'c+');
		if (false === $handle) {
			return $callback();
		}

		++$this->lifecycleLockDepth;
		try {
			flock($handle, LOCK_EX);

			return $callback();
		} finally {
			--$this->lifecycleLockDepth;
			flock($handle, LOCK_UN);
			fclose($handle);
		}
	}

	/**
	 * Strictly enforce that no other installed plugin owns the candidate's primary category.
	 *
	 * @throws PluginPrimaryCategoryConflictException
	 */
	public function assertNoPrimaryCategoryConflict(PluginManifest $candidate): void
	{
		$conflict = $this->getPrimaryCategoryConflict($candidate);
		if (null !== $conflict) {
			throw new PluginPrimaryCategoryConflictException(candidateSlug: $candidate->slug, primaryCategory: $conflict->category, conflictingPluginSlug: $conflict->pluginSlug, conflictingPluginName: $conflict->pluginName);
		}
	}

	/**
	 * @return list<array{plugin: string, pluginName: string, category: string, candidateRole: string, existingRole: string}>
	 */
	public function getSecondaryCategoryWarnings(PluginManifest $candidate): array
	{
		$installedManifests = array_map(
			static fn (array $plugin): PluginManifest => $plugin['manifest'],
			$this->getInstalled(),
		);

		return array_map(
			static fn (PluginCategoryOverlap $overlap): array => $overlap->toArray(),
			$this->categoryMatcher->findSecondaryOverlaps($candidate, $installedManifests),
		);
	}

	/**
	 * @param list<string>|null $siteIds
	 *
	 * @return list<array{site:string,plugin:string,action:string}>
	 */
	public function getActivationConflicts(PluginManifest $candidate, ?array $siteIds = null, bool $onlyInactiveSites = false): array
	{
		$sites = $this->resolveSites($siteIds);
		$installed = [];
		foreach ($this->getInstalled() as $slug => $plugin) {
			$installed[$slug] = $plugin['manifest'];
		}

		$conflicts = [];
		foreach ($sites as $site) {
			$configuration = $site->getConfiguration();
			if ($onlyInactiveSites && $this->isManifestActiveOnConfiguration($candidate, $configuration)) {
				continue;
			}
			$active = [];
			foreach ($installed as $activeSlug => $installedManifest) {
				if ($this->isManifestActiveOnConfiguration($installedManifest, $configuration)) {
					$active[] = $installedManifest;
				}
			}

			foreach ($this->actionMatcher->findConflicts($candidate, $active) as $conflict) {
				$conflicts[] = [
					'site' => (string) $site->getId(),
					'plugin' => $conflict->pluginSlug,
					'action' => $conflict->actionId,
				];
			}
		}

		return $conflicts;
	}

	/**
	 * @param list<string>|null $siteIds
	 *
	 * @return list<array{site:string,plugin:string,action:string}>
	 */
	public function assertCanActivateForSites(
		PluginManifest $candidate,
		?array $siteIds = null,
		bool $overrideConflicts = false,
		bool $onlyInactiveSites = true,
	): array {
		$conflicts = $this->getActivationConflicts($candidate, $siteIds, $onlyInactiveSites);
		if ([] !== $conflicts && !$overrideConflicts) {
			throw new PluginActionConflictException('Plugin action conflicts prevent activation.', $conflicts);
		}

		return $conflicts;
	}

	/**
	 * @param list<string>|null $siteIds
	 *
	 * @return list<Site>
	 */
	private function resolveSites(?array $siteIds): array
	{
		if (null === $siteIds) {
			return $this->getSites();
		}

		$sites = [];
		foreach ($siteIds as $siteId) {
			$site = $this->findSite($siteId);
			$sites[(string) $site->getId()] = $site;
		}

		return array_values($sites);
	}

	/**
	 * @param list<Site> $sites
	 *
	 * @return list<Site>
	 */
	private function sitesNeedingActivation(PluginManifest $manifest, array $sites): array
	{
		return array_values(array_filter(
			$sites,
			fn (Site $site): bool => !$this->isManifestActiveOnConfiguration($manifest, $site->getConfiguration()),
		));
	}

	private function isDefaultActiveManifest(PluginManifest $manifest): bool
	{
		return PluginManifest::ACTIVATION_DEFAULT_ON === $manifest->activationMode ||
			PluginManifest::ACTIVATION_REQUIRED === $manifest->activationMode;
	}

	private function isManifestActiveOnConfiguration(PluginManifest $manifest, \iikiti\CMS\Service\Configuration $configuration): bool
	{
		if (PluginManifest::ACTIVATION_REQUIRED === $manifest->activationMode) {
			return true;
		}

		$inactive = $configuration->getInactivePlugins();
		if (in_array($manifest->slug, $inactive, true)) {
			return false;
		}

		if (PluginManifest::ACTIVATION_DEFAULT_ON === $manifest->activationMode) {
			return true;
		}

		return in_array($manifest->slug, $configuration->getActivePlugins(), true);
	}

	private function assertDisableAllowed(PluginManifest $manifest): void
	{
		if (PluginManifest::ACTIVATION_REQUIRED === $manifest->activationMode) {
			throw new PluginException(sprintf('Built-in plugin "%s" is required and cannot be disabled.', $manifest->slug));
		}
	}

	private function findSite(string $siteId): Site
	{
		$site = $this->entityManager->find(Site::class, $siteId);
		if (!$site instanceof Site) {
			throw new PluginException(sprintf('Site "%s" was not found.', $siteId));
		}

		return $site;
	}

	private function requireInstalled(string $slug): PluginManifest
	{
		$installed = $this->getInstalled();
		if (!isset($installed[$slug])) {
			throw new PluginNotFoundException(sprintf('Plugin "%s" is not installed.', $slug));
		}

		return $installed[$slug]['manifest'];
	}

	/**
	 * Enforce the plugin's store review state for the current environment.
	 *
	 * @throws Exception\PluginStateException
	 */
	private function assertStateAllowed(PluginManifest $manifest, ?PluginPackage $package = null): void
	{
		if ($this->isBuiltIn($manifest->slug)) {
			return;
		}

		$installInfo = PluginInstallInfo::fromDirectory($this->loader->getInstalledPath().'/'.$manifest->slug) ??
			PluginInstallInfo::manual($manifest);
		$state = $installInfo->state;
		if (null !== $package) {
			$state = $package->state;
		}

		$this->validator->enforceState($state, $this->allowNonApproved, $this->environment, $this->allowExternalSources);
	}

	private function cleanupExternalSource(string $slug): void
	{
		if (null !== $this->externalSourceRepository) {
			$source = $this->externalSourceRepository->findBySlug($slug);
			if ($source instanceof ExternalPluginSource) {
				$this->entityManager->remove($source);
				$this->entityManager->flush();
			}
		}
		$this->externalCredentialStore?->delete($slug);
	}

	/**
	 * Validate the manifest's declared plugin dependencies against the plugins
	 * installed on disk.
	 */
	private function validateDependenciesFor(PluginManifest $manifest, string $installedSlug): void
	{
		$versions = [];
		foreach ($this->getInstalled() as $slug => $plugin) {
			if ($slug === $installedSlug) {
				continue;
			}
			$versions[$slug] = $plugin['manifest']->version;
		}

		$this->validator->validateDependencies($manifest, $versions);
	}

	private function contextFor(PluginManifest $manifest, ?string $siteId, ?PluginPackage $package = null): PluginContext
	{
		if ($this->isBuiltIn($manifest->slug)) {
			return new PluginContext(
				slug: $manifest->slug,
				version: $manifest->version,
				siteId: $siteId,
				environment: $this->environment,
				source: PluginSource::BuiltIn->value,
				state: PluginState::Published,
			);
		}

		$installInfo = PluginInstallInfo::fromDirectory($this->loader->getInstalledPath().'/'.$manifest->slug);

		$source = PluginSource::Manual->value;
		if (null !== $installInfo) {
			$source = $installInfo->source->value;
		}
		if (null !== $package) {
			$source = $package->source->value;
		}

		$state = PluginState::PendingReview;
		if (null !== $installInfo) {
			$state = $installInfo->state;
		}
		if (null !== $package) {
			$state = $package->state;
		}

		return new PluginContext(
			slug: $manifest->slug,
			version: $manifest->version,
			siteId: $siteId,
			environment: $this->environment,
			source: $source,
			state: $state,
		);
	}

	private function createBundleFromInstalled(string $slug): ?PluginBundle
	{
		$installed = $this->getInstalled();
		if (!isset($installed[$slug])) {
			return null;
		}

		return $this->createBundle($installed[$slug]['manifest'], $installed[$slug]['path']);
	}

	private function createBundle(PluginManifest $manifest, string $path): ?PluginBundle
	{
		PluginAutoloader::registerPlugin($manifest, $path);
		$class = $manifest->bundleClass;
		if (!class_exists($class)) {
			return null;
		}

		$bundle = new $class();
		if (!$bundle instanceof PluginBundle) {
			return null;
		}
		$bundle->setPluginManifest($manifest);

		return $bundle;
	}

	/**
	 * Ensure the activation symlink exists while the plugin is active somewhere.
	 */
	private function syncSymlink(string $slug): void
	{
		$activeSites = $this->getActiveSites($slug);
		$activeOnApp = $this->isActiveOnAnyApplication($slug);
		$linkPath = $this->loader->getActivePath().'/'.$slug;
		$installed = $this->loader->getInstalledPath().'/'.$slug;

		if ((count($activeSites) > 0 || $activeOnApp) && is_dir($installed)) {
			$this->ensureDirectory($this->loader->getActivePath());
			if (!is_link($linkPath) && !file_exists($linkPath)) {
				symlink('../installed/'.$slug, $linkPath);
			}

			return;
		}

		if (is_link($linkPath)) {
			unlink($linkPath);
		}
	}

	/**
	 * Extract a package into a temporary directory, validate its manifest and
	 * bundle class, and return both.
	 *
	 * @return array{0: string, 1: PluginManifest}
	 *
	 * @throws PluginException
	 */
	private function extractPackage(PluginPackage $package): array
	{
		if (1 !== preg_match(PluginManifest::SLUG_PATTERN, $package->slug)) {
			throw new SecurityViolationException(sprintf('Invalid plugin slug "%s".', $package->slug));
		}
		if (!is_file($package->filePath)) {
			throw new PluginNotFoundException(sprintf('Plugin package file "%s" does not exist.', $package->filePath));
		}

		$this->ensureDirectory($this->loader->getCachePath());
		$temp = $this->loader->getCachePath().'/extract-'.$package->slug.'-'.bin2hex(random_bytes(6));
		$this->ensureDirectory($temp);

		$previousPrefixDir = null;
		$registeredNamespace = null;
		try {
			$this->extractZip($package->filePath, $temp);

			$manifest = PluginManifest::fromFile($temp.'/'.PluginManifest::FILENAME);
			$this->validator->validateManifest($manifest, $package->source->isTrusted());
			$this->validator->validateComposerRequire($manifest, $package->source);
			$this->validator->validateNpmRequire($manifest, $package->source);

			$prefix = trim($manifest->namespace, '\\').'\\';
			$previousPrefixDir = PluginAutoloader::getPrefixes()[$prefix] ?? null;
			$registeredNamespace = $manifest->namespace;
			PluginAutoloader::registerPlugin($manifest, $temp);
			$this->validator->validateBundleClass($manifest, $temp);
		} catch (\Throwable $exception) {
			$this->deleteDirectory($temp);
			throw $exception;
		} finally {
			if (null !== $registeredNamespace) {
				if (null !== $previousPrefixDir) {
					PluginAutoloader::register($registeredNamespace, $previousPrefixDir);
				} else {
					PluginAutoloader::unregister($registeredNamespace);
				}
			}
		}

		return [$temp, $manifest];
	}

	private function extractZip(string $zipPath, string $targetDir): void
	{
		if (!class_exists(\ZipArchive::class)) {
			throw new PluginException('The zip extension is required to install plugins.');
		}

		$zip = new \ZipArchive();
		if (true !== $zip->open($zipPath)) {
			throw new PluginException(sprintf('Could not open plugin package "%s".', $zipPath));
		}

		$maxEntries = 5000;
		$maxUncompressedBytes = 100 * 1024 * 1024;
		if ($zip->numFiles > $maxEntries) {
			$zip->close();

			throw new SecurityViolationException(sprintf('Plugin package exceeds maximum entry count (%d).', $maxEntries));
		}

		$totalBytes = 0;
		$realTargetRoot = realpath($targetDir);
		if (false === $realTargetRoot) {
			$zip->close();

			throw new PluginException(sprintf('Target extraction directory "%s" does not exist.', $targetDir));
		}

		for ($i = 0; $i < $zip->numFiles; ++$i) {
			$name = $zip->getNameIndex($i);
			if (false === $name) {
				continue;
			}

			$normalized = str_replace('\\', '/', $name);
			if (str_contains($name, "\x00") || str_contains($normalized, '..') || str_starts_with($normalized, '/') || 1 === preg_match('/^[A-Za-z]:/', $normalized)) {
				$zip->close();

				throw new SecurityViolationException(sprintf('Plugin package contains an unsafe path "%s".', $name));
			}

			$opsys = 0;
			$attr = 0;
			if ($zip->getExternalAttributesIndex($i, $opsys, $attr) && \ZipArchive::OPSYS_UNIX === $opsys && 0o120000 === (($attr >> 16) & 0o170000)) {
				$zip->close();

				throw new SecurityViolationException(sprintf('Plugin package contains a disallowed symlink entry "%s".', $name));
			}

			$destPath = $realTargetRoot.'/'.ltrim($normalized, '/');
			if (str_ends_with($normalized, '/')) {
				$this->ensureDirectory($destPath);
				continue;
			}

			$this->ensureDirectory(dirname($destPath));
			$stream = $zip->getStreamIndex($i);
			if (false === $stream) {
				$zip->close();

				throw new PluginException(sprintf('Could not read entry "%s" from plugin package "%s".', $name, $zipPath));
			}

			$out = fopen($destPath, 'wb');
			if (false === $out) {
				fclose($stream);
				$zip->close();

				throw new PluginException(sprintf('Could not write entry "%s" while extracting plugin package.', $name));
			}

			try {
				while (!feof($stream)) {
					$chunk = fread($stream, 65536);
					if (false === $chunk) {
						throw new PluginException(sprintf('Could not read stream for entry "%s".', $name));
					}
					$chunkLen = strlen($chunk);
					if ($chunkLen > 0) {
						$totalBytes += $chunkLen;
						if ($totalBytes > $maxUncompressedBytes) {
							throw new SecurityViolationException('Plugin package exceeds maximum uncompressed size limit.');
						}
						if (false === fwrite($out, $chunk)) {
							throw new PluginException(sprintf('Could not write extracted data for entry "%s".', $name));
						}
					}
				}
			} catch (\Throwable $exception) {
				fclose($out);
				fclose($stream);
				$zip->close();
				@unlink($destPath);

				throw $exception;
			}

			fclose($out);
			fclose($stream);
		}

		$zip->close();
	}

	private function ensureDirectory(string $path): void
	{
		if (!is_dir($path) && !mkdir($path, 0o775, true) && !is_dir($path)) {
			throw new PluginException(sprintf('Could not create directory "%s".', $path));
		}
	}

	/**
	 * Move a directory, falling back to a recursive copy when rename() is not
	 * possible (e.g. across filesystems).
	 */
	private function moveDirectory(string $source, string $destination): void
	{
		if (@rename($source, $destination)) {
			return;
		}

		$this->copyDirectory($source, $destination);
		$this->deleteDirectory($source);
	}

	private function copyDirectory(string $source, string $destination): void
	{
		$this->ensureDirectory($destination);
		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator($source, \FilesystemIterator::SKIP_DOTS),
			\RecursiveIteratorIterator::SELF_FIRST,
		);
		foreach ($iterator as $item) {
			/** @var \SplFileInfo $item */
			$target = $destination.'/'.$iterator->getSubPathname();
			if ($item->isDir()) {
				$this->ensureDirectory($target);
			} elseif ($item->isLink() && false !== ($linkTarget = readlink($item->getPathname()))) {
				symlink($linkTarget, $target);
			} else {
				copy($item->getPathname(), $target);
			}
		}
	}

	/**
	 * Upsert the system-level install/version record.
	 *
	 * Written through the iikiti query builder rather than the raw DBAL
	 * connection so that every identifier and value is validated/bound: table
	 * and column names are checked against the identifier pattern, and values
	 * are passed as parameters. Best-effort: failures are logged and swallowed.
	 */
	private function recordInstall(PluginManifest $manifest, PluginPackage $package): void
	{
		try {
			$table = $this->registryTableName();

			$exists = $this->queryBuilderFactory->create();
			$existing = $exists->select('id')->
				from($table)->
				where($exists->expr()->eq('slug', $manifest->slug))->
				andWhere($exists->expr()->isNull('site_id'))->
				executeQuery()->
				fetchOne();

			$data = [
				'slug' => $manifest->slug,
				'site_id' => null,
				'version' => $manifest->version,
				'source' => $package->source->value,
				'state' => $package->state->value,
				'installed_at' => new \DateTimeImmutable()->format('Y-m-d H:i:s'),
			];

			if (false !== $existing) {
				unset($data['slug'], $data['site_id']);
				$update = $this->queryBuilderFactory->create();
				$update->update($table);
				foreach ($data as $column => $value) {
					$update->set($column, $update->parameter($value));
				}
				$update->where($update->expr()->eq('id', $existing));
				$update->executeStatement();
			} else {
				$insert = $this->queryBuilderFactory->create();
				$insert->insert($table);
				foreach ($data as $column => $value) {
					$insert->setValue($column, $insert->parameter($value));
				}
				$insert->executeStatement();
			}
		} catch (\Throwable $exception) {
			$this->logger?->warning('Could not record plugin installation.', [
				'plugin' => $manifest->slug,
				'exception' => $exception,
			]);
		}
	}

	/**
	 * Persist any DbObject STI discriminator keys owned by a plugin onto its
	 * system-level `plugin_registry` row so unloaded discriminators stay known.
	 * Best-effort: failures are logged and swallowed.
	 */
	private function syncDiscriminatorsForSlug(string $slug): void
	{
		$installed = $this->getInstalled();
		if (isset($installed[$slug])) {
			$this->syncDiscriminators($installed[$slug]['manifest']);
		}
	}

	private function syncDiscriminators(PluginManifest $manifest): void
	{
		$connection = $this->entityManager->getConnection();
		$useSavepoint = false;
		$savepoint = '';

		try {
			$discriminators = $this->collectPluginDiscriminators($manifest);
			if ([] === $discriminators) {
				return;
			}

			$useSavepoint = $connection->isTransactionActive() && $connection->getDatabasePlatform()->supportsSavepoints();
			if ($useSavepoint) {
				$savepoint = 'iikiti_sync_disc_'.bin2hex(random_bytes(4));
				$connection->createSavepoint($savepoint);
			}

			$table = $this->registryTableName();
			$select = $this->queryBuilderFactory->create();
			$existing = $select->select('id')->
				from($table)->
				where($select->expr()->eq('slug', $select->parameter($manifest->slug)))->
				andWhere($select->expr()->isNull('site_id'))->
				executeQuery()->
				fetchOne();

			if (false !== $existing) {
				$update = $this->queryBuilderFactory->create();
				$update->update($table)->
					set('discriminators', $update->parameter(json_encode($discriminators, JSON_THROW_ON_ERROR)))->
					where($update->expr()->eq('id', $existing))->
					executeStatement();
			}

			if ($useSavepoint) {
				$connection->releaseSavepoint($savepoint);
			}
		} catch (\Throwable $exception) {
			if ($useSavepoint && '' !== $savepoint) {
				try {
					$connection->rollbackSavepoint($savepoint);
				} catch (\Throwable) {
					// Best-effort cleanup; ignore savepoint teardown failures.
				}
			}
			$this->logger?->warning('Could not record plugin discriminators.', [
				'plugin' => $manifest->slug,
				'exception' => $exception,
			]);
		}
	}

	/**
	 * @return list<string>
	 */
	private function collectPluginDiscriminators(PluginManifest $manifest): array
	{
		$prefix = trim($manifest->namespace, '\\').'\\';
		$metadata = $this->entityManager->getClassMetadata(DbObject::class);
		$keys = [];
		foreach ($metadata->discriminatorMap as $discriminator => $class) {
			if (str_starts_with($class, $prefix)) {
				$keys[] = (string) $discriminator;
			}
		}

		return array_values(array_unique($keys));
	}

	private function recordRemove(string $slug): void
	{
		try {
			$qb = $this->queryBuilderFactory->create();
			$qb->delete($this->registryTableName())->
				where($qb->expr()->eq('slug', $slug))->
				executeStatement();
		} catch (\Throwable $exception) {
			$this->logger?->warning('Could not remove plugin records.', [
				'plugin' => $slug,
				'exception' => $exception,
			]);
		}
	}

	/**
	 * Fully-qualified plugin_registry table name, honouring the DB_SCHEMA
	 * convention applied to application entities.
	 */
	private function registryTableName(): string
	{
		try {
			$metadata = $this->entityManager->getClassMetadata(PluginRecord::class);
			$table = $metadata->getTableName();
			$schema = $metadata->getSchemaName();
		} catch (\Throwable) {
			$table = 'plugin_registry';
			$schema = null;
		}

		if (null === $schema || '' === $schema) {
			$schema = getenv('DB_SCHEMA');
			$schema = is_string($schema) ? $schema : '';
		}

		return '' === $schema ? $table : $schema.'.'.$table;
	}

	private function didRebuildFail(): bool
	{
		return $this->rebuilder->isEnabled() && !$this->rebuilder->wasLastRebuildSuccessful();
	}

	/**
	 * @param list<array{site: Site, config: \iikiti\CMS\Service\Configuration}>       $siteSnapshots
	 * @param list<array{app: Application, config: \iikiti\CMS\Service\Configuration}> $appSnapshots
	 * @param list<string>                                                             $executedMigrations
	 * @param list<string>                                                             $unused
	 *
	 * @return list<string> reverted migration versions
	 */
	private function rollbackFreshInstall(
		PluginManifest $manifest,
		string $target,
		array $siteSnapshots,
		array $appSnapshots,
		array $executedMigrations,
		array $unused,
		bool $packagesMutated,
		bool $wasAlreadyInstalled,
	): array {
		$this->restoreSnapshots($siteSnapshots, $appSnapshots);

		$linkPath = $this->loader->getActivePath().'/'.$manifest->slug;
		if (is_link($linkPath)) {
			@unlink($linkPath);
		}

		$revertedMigrations = [];
		if ([] !== $executedMigrations && null !== $this->migrationManager && is_dir($target)) {
			try {
				$revertedMigrations = $this->migrationManager->migrateDownVersions($manifest, $target, $executedMigrations)->executedVersions;
			} catch (\Throwable $exception) {
				$this->logger?->error('Failed to revert plugin migrations during install rollback.', [
					'plugin' => $manifest->slug,
					'exception' => $exception,
				]);
			}
		}

		if (!$wasAlreadyInstalled) {
			if (is_dir($target)) {
				$this->deleteDirectory($target);
			}
			$this->recordRemove($manifest->slug);
		}

		$this->invalidateInstalledCache();
		if ($packagesMutated) {
			try {
				$this->syncPluginPackages();
			} catch (\Throwable $exception) {
				$this->logger?->error('Failed to re-sync plugin packages during rollback.', [
					'plugin' => $manifest->slug,
					'exception' => $exception,
				]);
			}
		}

		return $revertedMigrations;
	}

	/**
	 * @param list<array{site: Site, config: \iikiti\CMS\Service\Configuration}>       $siteSnapshots
	 * @param list<array{app: Application, config: \iikiti\CMS\Service\Configuration}> $appSnapshots
	 */
	private function restoreSnapshots(array $siteSnapshots, array $appSnapshots): void
	{
		foreach ($siteSnapshots as $snapshot) {
			$snapshot['site']->setConfiguration($snapshot['config']);
		}
		foreach ($appSnapshots as $snapshot) {
			$snapshot['app']->setConfiguration($snapshot['config']);
		}
		if ([] !== $siteSnapshots || [] !== $appSnapshots) {
			$this->entityManager->flush();
		}
	}

	/**
	 * @param list<string> $revertedMigrations
	 * @param list<string> $unrevertedMigrations
	 */
	private function recordRollbackAudit(
		string $slug,
		string $operation,
		?string $rebuildError,
		array $revertedMigrations,
		array $unrevertedMigrations,
		bool $recoveryRebuildSucceeded,
	): void {
		$this->auditRecorder?->record(
			summary: sprintf('Automatically rolled back %s of plugin "%s" after container rebuild failure', $operation, $slug),
			action: 'plugin_rollback',
			objectType: 'plugin',
			details: [
				'slug' => $slug,
				'operation' => $operation,
				'rebuildError' => $rebuildError,
				'revertedMigrations' => $revertedMigrations,
				'unrevertedMigrations' => $unrevertedMigrations,
				'recoveryRebuildSucceeded' => $recoveryRebuildSucceeded,
			],
			actorType: 'system',
		);
	}

	private function restoreUpdatedPlugin(
		string $target,
		?string $backupDir,
		PluginManifest $previousManifest,
		?PluginInstallInfo $previousInstallInfo,
		bool $packagesMutated,
	): void {
		if (is_dir($target)) {
			$this->deleteDirectory($target);
		}
		if (null !== $backupDir && is_dir($backupDir)) {
			$this->moveDirectory($backupDir, $target);
		}
		$this->registry->add($previousManifest);
		if (is_dir($target)) {
			PluginAutoloader::registerPlugin($previousManifest, $target);
		}
		if (null !== $previousInstallInfo) {
			$this->recordInstall($previousManifest, new PluginPackage(
				slug: $previousManifest->slug,
				version: $previousManifest->version,
				filePath: '',
				source: $previousInstallInfo->source,
				state: $previousInstallInfo->state,
				checksum: $previousInstallInfo->checksum,
				signature: $previousInstallInfo->signature,
				signedBy: $previousInstallInfo->signedBy,
			));
		}
		$this->syncDiscriminators($previousManifest);
		$this->invalidateInstalledCache();
		$this->syncSymlink($previousManifest->slug);
		if ($packagesMutated) {
			try {
				$this->syncPluginPackages();
			} catch (\Throwable $exception) {
				$this->logger?->error('Failed to re-sync plugin packages during update rollback.', [
					'plugin' => $previousManifest->slug,
					'exception' => $exception,
				]);
			}
		}
	}

	private function deleteDirectory(string $path): void
	{
		if (!is_dir($path)) {
			return;
		}

		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
			\RecursiveIteratorIterator::CHILD_FIRST,
		);
		foreach ($iterator as $item) {
			/** @var \SplFileInfo $item */
			if ($item->isLink() || $item->isFile()) {
				unlink($item->getPathname());
			} elseif ($item->isDir()) {
				rmdir($item->getPathname());
			}
		}
		rmdir($path);
	}
}
