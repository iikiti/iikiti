<?php

declare(strict_types=1);

namespace iikiti\CMS\Plugin\Marketplace;

use iikiti\CMS\Entity\Plugin\ExternalPluginSource;
use iikiti\CMS\Plugin\Exception\PluginException;
use iikiti\CMS\Plugin\Exception\PluginNotFoundException;
use iikiti\CMS\Plugin\Exception\PluginStateException;
use iikiti\CMS\Plugin\External\ExternalPluginCredentialStore;
use iikiti\CMS\Plugin\External\ExternalPluginSourceRegistry;
use iikiti\CMS\Plugin\External\ExternalPluginWarning;
use iikiti\CMS\Plugin\External\Model\ExternalSourceConfig;
use iikiti\CMS\Plugin\External\Model\ExternalSourceCredentials;
use iikiti\CMS\Plugin\Migration\PluginMigrationManager;
use iikiti\CMS\Plugin\Migration\PluginMigrationPreview;
use iikiti\CMS\Plugin\PluginAutoloader;
use iikiti\CMS\Plugin\PluginDownloader;
use iikiti\CMS\Plugin\PluginManager;
use iikiti\CMS\Plugin\PluginManifest;
use iikiti\CMS\Plugin\PluginPackage;
use iikiti\CMS\Plugin\PluginSource;
use iikiti\CMS\Plugin\PluginState;
use iikiti\CMS\Repository\Plugin\ExternalPluginSourceRepository;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Downloads and cryptographically verifies a plugin package into an isolated
 * temporary staging directory (or inspects an already-installed plugin for
 * enablement) to produce a pre-install security, privacy, permission, outbound
 * channel, audit action, conflict, and dry-run DB migration SQL summary.
 */
final readonly class PluginInstallPreviewService
{
	public function __construct(
		private PluginDownloader $downloader,
		private PluginManager $pluginManager,
		private ?PluginMigrationManager $migrationManager = null,
		private ?ExternalPluginSourceRegistry $externalProviderRegistry = null,
		private ?ExternalPluginSourceRepository $externalSourceRepository = null,
		private ?ExternalPluginCredentialStore $externalCredentialStore = null,
		#[Autowire('%iikiti.plugin.allow_external_sources%')]
		private bool $allowExternalSources = false,
	) {
	}

	/**
	 * @param list<string> $siteIds
	 *
	 * @return array<string, mixed>
	 */
	public function preview(
		string $slug,
		?string $version = null,
		?string $storeUrl = null,
		array $siteIds = [],
		bool $activate = true,
		string $mode = 'install',
	): array {
		if (!in_array($mode, ['install', 'update', 'enable'], true)) {
			throw new PluginException(sprintf('Invalid preview mode "%s". Expected "install", "update", or "enable".', $mode));
		}

		if ('enable' === $mode) {
			return $this->previewInstalledEnable($slug, $siteIds);
		}

		$this->downloader->resolveSource($storeUrl);

		if ('update' === $mode) {
			$installed = $this->pluginManager->getInstalled();
			if (!isset($installed[$slug])) {
				throw new PluginNotFoundException(sprintf('Plugin "%s" is not installed.', $slug));
			}

			$externalSource = $this->externalSourceRepository?->findBySlug($slug);
			if ($externalSource instanceof ExternalPluginSource && null !== $this->externalProviderRegistry && $this->externalProviderRegistry->has($externalSource->getProvider())) {
				$provider = $this->externalProviderRegistry->get($externalSource->getProvider());
				if (!$provider->supportsUpdateChecking()) {
					throw new PluginException(sprintf('Plugin "%s" is managed via manual ZIP archive upload. Upload a new .zip archive via /api/admin/plugins/external/upload (mode=update) to preview an update.', $slug));
				}

				$credentials = $this->externalCredentialStore?->get($slug);

				return $this->previewExternal(
					providerKey: $externalSource->getProvider(),
					sourceConfig: [
						'repoUrl' => $externalSource->getRepoUrl(),
						'trackingMode' => $externalSource->getTrackingMode(),
						'trackedRef' => $externalSource->getTrackedRef(),
						'versionPolicy' => $externalSource->getVersionPolicy(),
						'allowPrerelease' => $externalSource->isAllowPrerelease(),
						'subpath' => $externalSource->getSubpath(),
						'authType' => $externalSource->getAuthType(),
						'sshKnownHosts' => $externalSource->getSshKnownHosts(),
						'expectedSlug' => $slug,
					],
					credentials: $credentials,
					siteIds: $siteIds,
					activate: $activate,
					mode: 'update',
					expectedSlug: $slug,
					requestedRef: $version,
				);
			}
		}

		if (null === $version || '' === trim($version)) {
			$currentVersion = '0.0.0';
			if ('update' === $mode) {
				$currentVersion = $this->pluginManager->getInstalled()[$slug]['manifest']->version;
			}
			$update = $this->downloader->checkForUpdate($slug, $currentVersion, $storeUrl);
			$version = isset($update['version']) ? (string) $update['version'] : null;
		}

		if (null === $version || '' === trim($version)) {
			throw new PluginException(sprintf('Could not resolve a version for "%s".', $slug));
		}

		$package = $this->downloader->download($slug, $version, $storeUrl);
		try {
			$expectedChecksum = $this->computeArchiveChecksum($package->filePath);

			[$tempDir, $manifest] = $this->pluginManager->extractAndValidatePackage($package);

			try {
				if ($manifest->slug !== $package->slug) {
					throw new PluginException(sprintf('Package slug "%s" does not match manifest slug "%s".', $package->slug, $manifest->slug));
				}

				if ('update' === $mode) {
					$activeSiteIds = array_map(
						static fn ($site): string => (string) $site->getId(),
						$this->pluginManager->getActiveSites($slug),
					);
					$conflicts = $this->pluginManager->getActivationConflicts($manifest, $activeSiteIds);
				} else {
					$targetSites = [] === $siteIds ? null : array_map('strval', $siteIds);
					$conflicts = $activate ? $this->pluginManager->getActivationConflicts($manifest, $targetSites) : [];
				}

				$migrationPreview = $this->previewMigrations($manifest, $tempDir);
				$primaryCategoryConflict = $this->pluginManager->getPrimaryCategoryConflict($manifest)?->toArray();
				$categoryWarnings = $this->pluginManager->getSecondaryCategoryWarnings($manifest);

				return $this->buildPreviewPayload(
					manifest: $manifest,
					mode: $mode,
					source: $package->source,
					state: $package->state,
					checksum: $expectedChecksum,
					checksumVerified: null !== $package->checksum && '' !== $package->checksum,
					signatureVerified: null !== $package->signature && '' !== $package->signature,
					signedBy: $package->signedBy,
					conflicts: $conflicts,
					primaryCategoryConflict: $primaryCategoryConflict,
					categoryWarnings: $categoryWarnings,
					migrationPreview: $migrationPreview,
					expectedChecksum: $expectedChecksum,
				);
			} finally {
				$this->deleteDirectory($tempDir);
			}
		} finally {
			if (is_file($package->filePath)) {
				@unlink($package->filePath);
			}
		}
	}

	/**
	 * Preview an external (non-store) plugin package from a Git repository or
	 * staged ZIP upload before install or update.
	 *
	 * @param array<string, mixed> $sourceConfig
	 * @param list<string>         $siteIds
	 *
	 * @return array<string, mixed>
	 */
	public function previewExternal(
		string $providerKey,
		array $sourceConfig,
		?ExternalSourceCredentials $credentials,
		array $siteIds = [],
		bool $activate = true,
		string $mode = 'install',
		?string $expectedSlug = null,
		?string $requestedRef = null,
	): array {
		if (!$this->allowExternalSources) {
			throw new PluginStateException('External/custom plugins are disabled. Set PLUGIN_ALLOW_EXTERNAL_SOURCES=true to enable them.');
		}
		if (null === $this->externalProviderRegistry) {
			throw new PluginException('ExternalPluginSourceRegistry is not configured.');
		}
		if (!in_array($mode, ['install', 'update'], true)) {
			throw new PluginException(sprintf('Invalid external preview mode "%s". Expected "install" or "update".', $mode));
		}

		if (null !== $expectedSlug) {
			$sourceConfig['expectedSlug'] = $expectedSlug;
		}
		$provider = $this->externalProviderRegistry->get($providerKey);
		$config = $provider->validateConfig($sourceConfig);

		$currentVersion = null;
		$currentCommitSha = null;
		if ('update' === $mode && null !== $expectedSlug) {
			$installed = $this->pluginManager->getInstalled();
			if (!isset($installed[$expectedSlug])) {
				throw new PluginNotFoundException(sprintf('Plugin "%s" is not installed.', $expectedSlug));
			}
			$currentVersion = $installed[$expectedSlug]['manifest']->version;
			$currentCommitSha = $this->externalSourceRepository?->findBySlug($expectedSlug)?->getInstalledCommitSha();
		}

		$target = $provider->resolveTarget($config, $currentVersion, $currentCommitSha, $requestedRef, $credentials);
		$package = $provider->fetchPackage($config, $target, $credentials);

		return $this->previewFetchedExternalPackage($package, $config, $target, $siteIds, $activate, $mode);
	}

	/**
	 * @param list<string> $siteIds
	 *
	 * @return array<string, mixed>
	 */
	private function previewFetchedExternalPackage(
		PluginPackage $package,
		ExternalSourceConfig $config,
		\iikiti\CMS\Plugin\External\Model\ExternalResolvedTarget $target,
		array $siteIds,
		bool $activate,
		string $mode,
	): array {
		try {
			$expectedChecksum = $this->computeArchiveChecksum($package->filePath);
			// Static-only validation: never register an autoloader or execute untrusted
			// PHP code during external preview before warning acknowledgement.
			[$tempDir, $manifest] = $this->pluginManager->extractAndValidatePackageStatically($package);

			try {
				if ($manifest->slug !== $package->slug) {
					throw new PluginException(sprintf('Package slug "%s" does not match manifest slug "%s".', $package->slug, $manifest->slug));
				}

				if ('update' === $mode) {
					$activeSiteIds = array_map(
						static fn ($site): string => (string) $site->getId(),
						$this->pluginManager->getActiveSites($manifest->slug),
					);
					$conflicts = $this->pluginManager->getActivationConflicts($manifest, $activeSiteIds);
				} else {
					$targetSites = [] === $siteIds ? null : array_map('strval', $siteIds);
					$conflicts = $activate ? $this->pluginManager->getActivationConflicts($manifest, $targetSites) : [];
				}

				$migrationFiles = $this->listMigrationFilesStatically($tempDir);
				$migrationPreview = new PluginMigrationPreview(
					$manifest->slug,
					$manifest->namespace.'\\Migrations',
					$migrationFiles,
					[],
					true,
				);
				$primaryCategoryConflict = $this->pluginManager->getPrimaryCategoryConflict($manifest)?->toArray();
				$categoryWarnings = $this->pluginManager->getSecondaryCategoryWarnings($manifest);

				$payload = $this->buildPreviewPayload(
					manifest: $manifest,
					mode: $mode,
					source: $package->source,
					state: $package->state,
					checksum: $expectedChecksum,
					checksumVerified: null !== $package->checksum && '' !== $package->checksum,
					signatureVerified: false,
					signedBy: null,
					conflicts: $conflicts,
					primaryCategoryConflict: $primaryCategoryConflict,
					categoryWarnings: $categoryWarnings,
					migrationPreview: $migrationPreview,
					expectedChecksum: $expectedChecksum,
				);

				$payload['migrations']['staticOnly'] = true;

				$payload['security']['isExternal'] = true;
				$payload['security']['warning'] = ExternalPluginWarning::toArray();
				$payload['externalSource'] = [
					'provider' => $config->provider,
					'repoUrl' => $config->repoUrl,
					'trackingMode' => $config->trackingMode->value,
					'trackedRef' => $config->trackedRef,
					'versionPolicy' => $config->versionPolicy->value,
					'resolvedRef' => $target->ref,
					'resolvedCommitSha' => $package->externalMetadata['installedCommitSha'] ?? $target->commitSha,
					'releaseNotes' => $target->releaseNotes,
					'blockedMajorVersion' => $target->blockedMajorVersion,
				];

				return $payload;
			} finally {
				$this->deleteDirectory($tempDir);
			}
		} finally {
			if (is_file($package->filePath)) {
				@unlink($package->filePath);
			}
		}
	}

	/**
	 * @param list<string> $siteIds
	 *
	 * @return array<string, mixed>
	 */
	private function previewInstalledEnable(string $slug, array $siteIds): array
	{
		$installed = $this->pluginManager->getInstalled();
		if (!isset($installed[$slug])) {
			throw new PluginNotFoundException(sprintf('Plugin "%s" is not installed.', $slug));
		}

		$entry = $installed[$slug];
		$manifest = $entry['manifest'];
		$installInfo = $entry['installInfo'];
		$builtIn = true === ($entry['builtIn'] ?? false);

		$targetSites = [] === $siteIds ? null : array_map('strval', $siteIds);
		$conflicts = $this->pluginManager->getActivationConflicts($manifest, $targetSites, true);
		$primaryCategoryConflict = $this->pluginManager->getPrimaryCategoryConflict($manifest)?->toArray();
		$categoryWarnings = $this->pluginManager->getSecondaryCategoryWarnings($manifest);

		$prefix = trim($manifest->namespace, '\\').'\\';
		$previousDir = PluginAutoloader::getPrefixes()[$prefix] ?? null;
		PluginAutoloader::registerPlugin($manifest, $entry['path']);
		try {
			$migrationPreview = $this->previewMigrations($manifest, $entry['path']);
		} finally {
			if (null !== $previousDir) {
				PluginAutoloader::register($manifest->namespace, $previousDir);
			} else {
				PluginAutoloader::unregister($manifest->namespace);
			}
		}

		return $this->buildPreviewPayload(
			manifest: $manifest,
			mode: 'enable',
			source: null !== $installInfo ? $installInfo->source : ($builtIn ? PluginSource::BuiltIn : PluginSource::Manual),
			state: null !== $installInfo ? $installInfo->state : ($builtIn ? PluginState::Published : PluginState::PendingReview),
			checksum: $installInfo?->checksum,
			checksumVerified: $builtIn || (null !== $installInfo?->checksum && '' !== $installInfo->checksum),
			signatureVerified: $builtIn || (null !== $installInfo?->signature && '' !== $installInfo->signature),
			signedBy: $installInfo?->signedBy,
			conflicts: $conflicts,
			primaryCategoryConflict: $primaryCategoryConflict,
			categoryWarnings: $categoryWarnings,
			migrationPreview: $migrationPreview,
			expectedChecksum: null,
		);
	}

	private function previewMigrations(PluginManifest $manifest, string $pluginPath): PluginMigrationPreview
	{
		if (null === $this->migrationManager) {
			return new PluginMigrationPreview($manifest->slug, $manifest->namespace.'\\Migrations', [], [], true);
		}

		return $this->migrationManager->previewUp($manifest, $pluginPath);
	}

	/**
	 * List migration PHP files inside an untrusted plugin directory without
	 * loading or executing any PHP code.
	 *
	 * @return list<string>
	 */
	private function listMigrationFilesStatically(string $pluginPath): array
	{
		$files = [];
		foreach (['src/Migrations', 'migrations'] as $dir) {
			$fullDir = rtrim($pluginPath, '/\\').'/'.$dir;
			if (!is_dir($fullDir)) {
				continue;
			}
			$entries = glob($fullDir.'/*.php');
			if (!is_array($entries)) {
				continue;
			}
			foreach ($entries as $entry) {
				$files[] = $dir.'/'.basename($entry);
			}
		}
		sort($files);

		return $files;
	}

	/**
	 * @param list<array{site: string, plugin: string, action: string}>                                                      $conflicts
	 * @param array{plugin: string, pluginName: string, category: string, candidateRole: string, existingRole: string}|null  $primaryCategoryConflict
	 * @param list<array{plugin: string, pluginName: string, category: string, candidateRole: string, existingRole: string}> $categoryWarnings
	 *
	 * @return array<string, mixed>
	 */
	private function buildPreviewPayload(
		PluginManifest $manifest,
		string $mode,
		PluginSource $source,
		PluginState $state,
		?string $checksum,
		bool $checksumVerified,
		bool $signatureVerified,
		?string $signedBy,
		array $conflicts,
		?array $primaryCategoryConflict,
		array $categoryWarnings,
		PluginMigrationPreview $migrationPreview,
		?string $expectedChecksum,
	): array {
		return [
			'mode' => $mode,
			'security' => [
				'source' => $source->value,
				'state' => $state->value,
				'checksum' => $checksum,
				'checksumVerified' => $checksumVerified,
				'signatureVerified' => $signatureVerified,
				'signedBy' => $signedBy,
				'usesReservedVendor' => $manifest->usesReservedVendor(),
				'iikitiVersion' => $manifest->iikitiVersion,
			],
			'manifest' => [
				'slug' => $manifest->slug,
				'name' => $manifest->name,
				'version' => $manifest->version,
				'kind' => $manifest->kind,
				'category' => $manifest->getTopLevelCategory(),
				'primaryCategory' => $manifest->primaryCategory,
				'secondaryCategories' => $manifest->secondaryCategories,
				'tags' => $manifest->tags,
				'description' => $manifest->description,
				'license' => $manifest->license,
				'authors' => $manifest->authors,
				'scope' => $manifest->scope,
				'activationMode' => $manifest->activationMode,
				'dependencies' => $manifest->dependencies,
				'composerRequire' => $manifest->composerRequire,
				'npmRequire' => $manifest->npmRequire,
			],
			'permissions' => $manifest->permissions,
			'capabilities' => $manifest->capabilities,
			'actions' => [
				'claims' => $manifest->actions,
				'conflicts' => $manifest->actionConflicts,
			],
			'privacy' => $manifest->privacy,
			'outboundChannels' => $manifest->outboundChannels,
			'auditActions' => $manifest->auditActions,
			'conflicts' => $conflicts,
			'primaryCategoryConflict' => $primaryCategoryConflict,
			'categoryWarnings' => $categoryWarnings,
			'migrations' => $migrationPreview->toArray(),
			'expectedChecksum' => $expectedChecksum,
		];
	}

	private function computeArchiveChecksum(string $filePath): string
	{
		$hash = hash_file('sha256', $filePath);
		if (false === $hash) {
			throw new PluginException(sprintf('Could not compute SHA-256 checksum for "%s".', $filePath));
		}

		return 'sha256:'.strtolower($hash);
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
				@unlink($item->getPathname());
			} elseif ($item->isDir()) {
				@rmdir($item->getPathname());
			}
		}
		@rmdir($path);
	}
}
