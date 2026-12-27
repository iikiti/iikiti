<?php

declare(strict_types=1);

namespace iikiti\CMS\State\Processor;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\ApiResource\PluginOperation;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Entity\Plugin\ExternalPluginSource;
use iikiti\CMS\Plugin\Exception\PluginActionConflictException;
use iikiti\CMS\Plugin\Exception\PluginContainerRebuildException;
use iikiti\CMS\Plugin\Exception\PluginException;
use iikiti\CMS\Plugin\Exception\PluginNotFoundException;
use iikiti\CMS\Plugin\Exception\PluginPrimaryCategoryConflictException;
use iikiti\CMS\Plugin\Exception\PluginStateException;
use iikiti\CMS\Plugin\Exception\SecurityViolationException;
use iikiti\CMS\Plugin\External\ExternalPluginCredentialStore;
use iikiti\CMS\Plugin\External\ExternalPluginSourceRegistry;
use iikiti\CMS\Plugin\External\ExternalPluginWarning;
use iikiti\CMS\Plugin\Marketplace\PluginInstallPreviewService;
use iikiti\CMS\Plugin\PluginAutoloader;
use iikiti\CMS\Plugin\PluginDownloader;
use iikiti\CMS\Plugin\PluginLoader;
use iikiti\CMS\Plugin\PluginManager;
use iikiti\CMS\Plugin\PluginPackage;
use iikiti\CMS\Plugin\PluginValidator;
use iikiti\CMS\Repository\Plugin\ExternalPluginSourceRepository;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\CMS\Security\SudoModeGuard;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * Handles plugin management operations issued through the admin API.
 *
 * @implements ProcessorInterface<PluginOperation, PluginOperation|JsonResponse>
 */
#[AutoconfigureTag('api_platform.state_processor')]
readonly class PluginProcessor implements ProcessorInterface
{
	public function __construct(
		private PluginManager $pluginManager,
		private PluginDownloader $pluginDownloader,
		private PluginValidator $validator,
		private PluginLoader $loader,
		private AuditRecorder $auditRecorder,
		private SudoModeGuard $sudoMode,
		private ?Security $security = null,
		private ?SiteAccessPolicy $siteAccessPolicy = null,
		private ?PluginInstallPreviewService $previewService = null,
		#[Autowire('%kernel.debug%')]
		private bool $debug = false,
		private ?ExternalPluginSourceRepository $externalSourceRepository = null,
		private ?ExternalPluginSourceRegistry $externalProviderRegistry = null,
		private ?ExternalPluginCredentialStore $externalCredentialStore = null,
		private ?EntityManagerInterface $entityManager = null,
		#[Autowire('%iikiti.plugin.allow_external_sources%')]
		private bool $allowExternalSources = false,
	) {
	}

	#[\Override]
	public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
	{
		$user = $this->security?->getUser();
		if (!$user instanceof User || null === $this->siteAccessPolicy || !$this->siteAccessPolicy->isGlobalAdmin($user)) {
			throw new AccessDeniedHttpException('Only global administrators can manage plugins.');
		}

		$operationName = (string) $operation->getName();
		$this->sudoMode->requireRecentAuthentication();

		try {
			match ($operationName) {
				'admin_plugin_install' => $this->install($data),
				'admin_plugin_update' => $this->update($data),
				'admin_plugin_remove' => $this->remove($data),
				'admin_plugin_enable' => $this->enable($data),
				'admin_plugin_disable' => $this->disable($data),
				'admin_plugin_verify' => $this->verify($data),
				'admin_plugin_preview' => $this->preview($data),
				default => throw new PluginException(sprintf('Unknown plugin operation "%s".', $operationName)),
			};
		} catch (PluginContainerRebuildException $exception) {
			$result = $exception->toResultArray();
			if (!$this->debug) {
				$result['rebuildError'] = null;
			}

			return new JsonResponse([
				'success' => false,
				'error' => $exception->getMessage(),
				'message' => $exception->getMessage(),
				'result' => $result,
			], 422);
		} catch (PluginException $exception) {
			$data->success = false;
			$data->message = $exception->getMessage();
			if ($exception instanceof PluginPrimaryCategoryConflictException) {
				$headers = [
					'X-Plugin-Primary-Category-Conflict' => json_encode($exception->toArray(), JSON_THROW_ON_ERROR),
				];

				throw new ConflictHttpException($exception->getMessage(), $exception, 0, $headers);
			}

			if ($exception instanceof PluginActionConflictException) {
				$headerConflicts = array_slice($exception->getConflicts(), 0, 32);
				$headers = [
					'X-Plugin-Action-Conflicts' => json_encode($headerConflicts, JSON_THROW_ON_ERROR),
				];
				if (count($exception->getConflicts()) > count($headerConflicts)) {
					$headers['X-Plugin-Action-Conflicts-Truncated'] = 'true';
				}

				throw new ConflictHttpException($exception->getMessage(), $exception, 0, $headers);
			}

			if ($exception instanceof PluginNotFoundException) {
				throw new NotFoundHttpException($exception->getMessage(), $exception);
			}

			throw new UnprocessableEntityHttpException($exception->getMessage(), $exception);
		}

		return $data;
	}

	private function install(PluginOperation $operation): void
	{
		$this->pluginDownloader->resolveSource($operation->storeUrl);

		$version = $operation->version;
		if (null === $version) {
			$update = $this->pluginDownloader->checkForUpdate($operation->slug, '0.0.0', $operation->storeUrl);
			$version = isset($update['version']) ? (string) $update['version'] : null;
		}
		if (null === $version) {
			throw new PluginException(sprintf('Could not resolve a version for "%s".', $operation->slug));
		}

		$package = $this->pluginDownloader->download($operation->slug, $version, $operation->storeUrl);
		try {
			$this->assertExpectedChecksum($package, $operation->expectedChecksum);
			$siteIds = [] === $operation->sites ? null : array_map('strval', $operation->sites);
			$installed = $this->pluginManager->installAndActivate($package, $operation->activate, $siteIds, $operation->forceConflicts);
			$manifest = $installed['manifest'];
			$activatedSites = $installed['activatedSites'];
			$conflicts = $installed['conflicts'];
			$categoryWarnings = $installed['categoryWarnings'];

			if ($operation->activate) {
				$this->recordConflictOverride($operation, $conflicts);
			} else {
				$activeSiteIds = array_map(
					static fn ($site): string => (string) $site->getId(),
					$this->pluginManager->getActiveSites($manifest->slug),
				);
				$inactiveConflicts = $this->pluginManager->getActivationConflicts($manifest, $activeSiteIds);
				$this->recordConflictOverride($operation, $inactiveConflicts);
			}
		} finally {
			if (is_file($package->filePath)) {
				@unlink($package->filePath);
			}
		}

		$operation->success = true;
		$operation->message = sprintf('Installed %s %s.', $manifest->name, $manifest->version);
		$operation->result = [
			'slug' => $manifest->slug,
			'version' => $manifest->version,
			'categoryWarnings' => $categoryWarnings,
		];
		if (null !== $activatedSites) {
			$operation->message .= sprintf(' Enabled for %d site(s).', $activatedSites);
			$operation->result['activatedSites'] = $activatedSites;
		}
		if ([] !== $categoryWarnings) {
			$operation->message .= sprintf(' Warning: %d secondary category overlap(s) detected.', count($categoryWarnings));
		}
	}

	private function update(PluginOperation $operation): void
	{
		$this->requireInstalled($operation->slug);
		$current = $this->pluginManager->getInstalled()[$operation->slug]['manifest']->version;

		$externalSource = $this->externalSourceRepository?->findBySlug($operation->slug);
		if ($externalSource instanceof ExternalPluginSource && null !== $this->externalProviderRegistry && $this->externalProviderRegistry->has($externalSource->getProvider())) {
			$provider = $this->externalProviderRegistry->get($externalSource->getProvider());
			if (!$provider->supportsUpdateChecking()) {
				$operation->success = true;
				$operation->message = sprintf('Plugin "%s" is managed via manual ZIP archive upload. Upload a new archive to update it.', $operation->slug);

				return;
			}

			$this->updateFromExternal($operation, $externalSource, $current);

			return;
		}

		$this->pluginDownloader->resolveSource($operation->storeUrl);

		$version = $operation->version;
		if (null === $version) {
			$update = $this->pluginDownloader->checkForUpdate($operation->slug, $current, $operation->storeUrl);
			if (null === $update || !isset($update['version'])) {
				$operation->success = true;
				$operation->message = sprintf('Plugin "%s" is up to date.', $operation->slug);

				return;
			}
			$version = (string) $update['version'];
		}

		if ($version === $current) {
			$operation->success = true;
			$operation->message = sprintf('Plugin "%s" is already at version %s.', $operation->slug, $current);

			return;
		}

		if ($operation->dryRun) {
			$operation->success = true;
			$operation->message = sprintf('Update available: %s -> %s.', $current, $version);
			$operation->result = ['version' => $version];

			return;
		}

		$package = $this->pluginDownloader->download($operation->slug, $version, $operation->storeUrl);
		try {
			$this->assertExpectedChecksum($package, $operation->expectedChecksum);
			$manifest = $this->pluginManager->updatePackage($package, $operation->forceConflicts);
		} finally {
			if (is_file($package->filePath)) {
				@unlink($package->filePath);
			}
		}
		$activeSiteIds = array_map(
			static fn ($site): string => (string) $site->getId(),
			$this->pluginManager->getActiveSites($manifest->slug),
		);
		$conflicts = $this->pluginManager->getActivationConflicts($manifest, $activeSiteIds);
		$this->recordConflictOverride($operation, $conflicts);
		$categoryWarnings = $this->pluginManager->getSecondaryCategoryWarnings($manifest);

		$operation->success = true;
		$operation->message = sprintf('Updated to %s.', $manifest->version);
		$operation->result = [
			'slug' => $manifest->slug,
			'version' => $manifest->version,
			'categoryWarnings' => $categoryWarnings,
		];
		if ([] !== $categoryWarnings) {
			$operation->message .= sprintf(' Warning: %d secondary category overlap(s) detected.', count($categoryWarnings));
		}
	}

	private function updateFromExternal(PluginOperation $operation, ExternalPluginSource $externalSource, string $currentVersion): void
	{
		if (!$this->allowExternalSources) {
			throw new PluginStateException('External/custom plugins are disabled. Set PLUGIN_ALLOW_EXTERNAL_SOURCES=true to enable them.');
		}
		if (null === $this->externalProviderRegistry) {
			throw new PluginException('ExternalPluginSourceRegistry is not configured.');
		}

		$provider = $this->externalProviderRegistry->get($externalSource->getProvider());
		$config = $provider->validateConfig([
			'repoUrl' => $externalSource->getRepoUrl(),
			'trackingMode' => $externalSource->getTrackingMode(),
			'trackedRef' => $externalSource->getTrackedRef(),
			'versionPolicy' => $externalSource->getVersionPolicy(),
			'allowPrerelease' => $externalSource->isAllowPrerelease(),
			'subpath' => $externalSource->getSubpath(),
			'authType' => $externalSource->getAuthType(),
			'sshKnownHosts' => $externalSource->getSshKnownHosts(),
			'expectedSlug' => $operation->slug,
		]);
		$credentials = $this->externalCredentialStore?->get($operation->slug);

		if ($operation->dryRun) {
			$updateInfo = $provider->checkForUpdate($config, $currentVersion, $externalSource->getInstalledCommitSha(), $credentials);
			if (null === $updateInfo || !$updateInfo->updateAvailable) {
				$operation->success = true;
				$operation->message = null !== $updateInfo?->blockedMajorVersion ?
					sprintf('Plugin "%s" is up to date under policy "%s" (major version %s is available but excluded).', $operation->slug, $config->versionPolicy->value, $updateInfo->blockedMajorVersion) :
					sprintf('Plugin "%s" is up to date.', $operation->slug);
				$operation->result = ['blockedMajorVersion' => $updateInfo?->blockedMajorVersion];

				return;
			}

			$operation->success = true;
			$targetLabel = $updateInfo->availableVersion ?? $updateInfo->availableCommitSha ?? $updateInfo->availableRef ?? 'unknown';
			$operation->message = sprintf('Update available: %s -> %s (%s).', $currentVersion, $targetLabel, $updateInfo->availableRef ?? '');
			$operation->result = $updateInfo->toArray();

			return;
		}

		if (null === $operation->version || '' === trim($operation->version)) {
			$updateInfo = $provider->checkForUpdate($config, $currentVersion, $externalSource->getInstalledCommitSha(), $credentials);
			if (null === $updateInfo || !$updateInfo->updateAvailable) {
				$operation->success = true;
				$operation->message = null !== $updateInfo?->blockedMajorVersion ?
					sprintf('Plugin "%s" is up to date under policy "%s" (major version %s is available but excluded).', $operation->slug, $config->versionPolicy->value, $updateInfo->blockedMajorVersion) :
					sprintf('Plugin "%s" is up to date.', $operation->slug);
				$operation->result = ['blockedMajorVersion' => $updateInfo?->blockedMajorVersion];

				return;
			}
		}

		if (!$operation->acknowledgeSecurityWarning) {
			throw new PluginException('You must explicitly acknowledge the unmonitored external plugin security warning (acknowledgeSecurityWarning: true).');
		}
		if (null === $operation->expectedChecksum || '' === trim($operation->expectedChecksum)) {
			throw new SecurityViolationException('A previewed package SHA-256 expectedChecksum is required to update an external plugin.');
		}

		$target = $provider->resolveTarget($config, $currentVersion, $externalSource->getInstalledCommitSha(), $operation->version, $credentials);
		$package = $provider->fetchPackage($config, $target, $credentials);
		try {
			$this->assertExpectedChecksum($package, $operation->expectedChecksum);
			$now = new \DateTimeImmutable();
			$extMeta = ($package->externalMetadata ?? []) + [
				'warningAcknowledgedAt' => $now->format(\DateTimeInterface::ATOM),
				'warningVersion' => ExternalPluginWarning::WARNING_VERSION,
			];
			$enriched = new PluginPackage(
				slug: $package->slug,
				version: $package->version,
				filePath: $package->filePath,
				source: $package->source,
				state: $package->state,
				checksum: $package->checksum,
				signature: $package->signature,
				signedBy: $package->signedBy,
				externalMetadata: $extMeta,
			);
			$manifest = $this->pluginManager->updatePackage($enriched, $operation->forceConflicts);

			$user = $this->security?->getUser();
			$externalSource->setInstalledRef($extMeta['installedRef'] ?? $target->ref);
			$externalSource->setInstalledCommitSha($extMeta['installedCommitSha'] ?? $target->commitSha);
			$externalSource->clearAvailableUpdate();
			$externalSource->acknowledgeWarning(ExternalPluginWarning::WARNING_VERSION, $user instanceof User ? $user->getId() : null);
			$learnedHosts = $extMeta['learnedSshKnownHosts'] ?? $target->learnedSshKnownHosts;
			if (null !== $learnedHosts && (null === $externalSource->getSshKnownHosts() || '' === trim($externalSource->getSshKnownHosts()))) {
				$externalSource->setSshKnownHosts($learnedHosts);
			}
			$this->entityManager?->flush();

			$this->auditRecorder->record(
				summary: sprintf('Updated external plugin "%s" from %s to %s', $manifest->slug, $currentVersion, $manifest->version),
				action: 'external_plugin_updated',
				objectType: 'plugin',
				details: [
					'slug' => $manifest->slug,
					'fromVersion' => $currentVersion,
					'toVersion' => $manifest->version,
					'provider' => $externalSource->getProvider(),
					'repoUrl' => $externalSource->getRepoUrl(),
					'resolvedRef' => $externalSource->getInstalledRef(),
					'resolvedCommitSha' => $externalSource->getInstalledCommitSha(),
					'warningVersion' => ExternalPluginWarning::WARNING_VERSION,
					'warningAcknowledged' => true,
				],
			);
		} finally {
			if (is_file($package->filePath)) {
				@unlink($package->filePath);
			}
		}

		$categoryWarnings = $this->pluginManager->getSecondaryCategoryWarnings($manifest);
		$operation->success = true;
		$operation->message = sprintf('Updated external plugin to %s.', $manifest->version);
		$operation->result = [
			'slug' => $manifest->slug,
			'version' => $manifest->version,
			'installedRef' => $externalSource->getInstalledRef(),
			'installedCommitSha' => $externalSource->getInstalledCommitSha(),
			'categoryWarnings' => $categoryWarnings,
		];
	}

	private function remove(PluginOperation $operation): void
	{
		$this->requireInstalled($operation->slug);
		$this->pluginManager->remove($operation->slug, $operation->purgeData);
		$this->auditRecorder->record(
			summary: sprintf('Removed plugin "%s"%s', $operation->slug, $operation->purgeData ? ' (purged database tables)' : ''),
			action: 'removed_plugin',
			objectType: 'plugin',
			details: ['slug' => $operation->slug, 'purgeData' => $operation->purgeData],
		);

		$operation->success = true;
		$operation->message = sprintf('Removed plugin "%s".', $operation->slug);
	}

	private function enable(PluginOperation $operation): void
	{
		$this->requireInstalled($operation->slug);
		$manifest = $this->pluginManager->getInstalled()[$operation->slug]['manifest'];
		$siteIds = [] === $operation->sites ? null : array_map('strval', $operation->sites);
		$conflicts = $this->pluginManager->getActivationConflicts($manifest, $siteIds, true);
		$count = $this->activateScope($operation);
		$this->recordConflictOverride($operation, $conflicts);
		$categoryWarnings = $this->pluginManager->getSecondaryCategoryWarnings($manifest);

		$operation->success = true;
		$operation->message = sprintf('Enabled plugin "%s" for %d site(s).', $operation->slug, $count);
		$operation->result = [
			'count' => $count,
			'categoryWarnings' => $categoryWarnings,
		];
		if ([] !== $categoryWarnings) {
			$operation->message .= sprintf(' Warning: %d secondary category overlap(s) detected.', count($categoryWarnings));
		}
	}

	private function disable(PluginOperation $operation): void
	{
		$this->requireInstalled($operation->slug);
		$count = $this->deactivateScope($operation);

		$operation->success = true;
		$operation->message = sprintf('Disabled plugin "%s" for %d site(s).', $operation->slug, $count);
		$operation->result = ['count' => $count];
	}

	private function verify(PluginOperation $operation): void
	{
		$this->requireInstalled($operation->slug);

		$operation->success = true;
		$operation->message = 'Plugin verified.';
		$operation->result = $this->verifyChecks($operation->slug);
	}

	private function preview(PluginOperation $operation): void
	{
		if (null === $this->previewService) {
			throw new PluginException('PluginInstallPreviewService is not configured.');
		}

		$result = $this->previewService->preview(
			slug: $operation->slug,
			version: $operation->version,
			storeUrl: $operation->storeUrl,
			siteIds: array_map('strval', $operation->sites),
			activate: $operation->activate,
			mode: $operation->mode,
		);

		$operation->success = true;
		$operation->message = 'Plugin preview ready.';
		$operation->result = $result;
	}

	private function assertExpectedChecksum(PluginPackage $package, ?string $expectedChecksum): void
	{
		if (null === $expectedChecksum || '' === trim($expectedChecksum)) {
			if ($package->source->isExternal()) {
				throw new SecurityViolationException('A previewed package SHA-256 expectedChecksum is required for external plugins.');
			}

			return;
		}
		$actualHash = hash_file('sha256', $package->filePath);
		if (false === $actualHash) {
			throw new SecurityViolationException('Could not verify downloaded package checksum.');
		}
		$actual = 'sha256:'.strtolower($actualHash);
		$expected = strtolower(trim($expectedChecksum));
		if (!str_starts_with($expected, 'sha256:')) {
			$expected = 'sha256:'.$expected;
		}
		if (!hash_equals($expected, $actual)) {
			throw new SecurityViolationException('Downloaded plugin package checksum does not match the previewed package. Please re-preview before installing.');
		}
	}

	/**
	 * @return int the number of sites actually activated
	 */
	private function activateScope(PluginOperation $operation): int
	{
		if ([] === $operation->sites) {
			return $this->pluginManager->activateForAllSites($operation->slug, $operation->forceConflicts);
		}

		return $this->pluginManager->activateForSites($operation->slug, array_map('strval', $operation->sites), $operation->forceConflicts);
	}

	/**
	 * @param list<array{site:string,plugin:string,action:string}> $conflicts
	 */
	private function recordConflictOverride(PluginOperation $operation, array $conflicts): void
	{
		if (!$operation->forceConflicts || [] === $conflicts) {
			return;
		}

		$this->auditRecorder->record(
			summary: sprintf('Enabled plugin "%s" despite declared action conflicts', $operation->slug),
			action: 'enabled_plugin',
			objectType: 'Plugin',
			details: ['plugin' => $operation->slug, 'conflicts' => $conflicts],
		);
	}

	/**
	 * @return int the number of sites actually deactivated
	 */
	private function deactivateScope(PluginOperation $operation): int
	{
		if ([] === $operation->sites) {
			return $this->pluginManager->disableForAllSites($operation->slug);
		}

		return $this->pluginManager->disableForSites($operation->slug, array_map('strval', $operation->sites));
	}

	/**
	 * @return array<string,bool|string>
	 */
	private function verifyChecks(string $slug): array
	{
		$plugin = $this->pluginManager->getInstalled()[$slug];
		$manifest = $plugin['manifest'];
		$builtIn = true === ($plugin['builtIn'] ?? false);

		$this->validator->validateManifest($manifest, $builtIn || ($plugin['installInfo']?->source->isTrusted() ?? false));
		PluginAutoloader::registerPlugin($manifest, $plugin['path']);
		$this->validator->validateBundleClass($manifest, $plugin['path']);

		$linkPath = $this->loader->getActivePath().'/'.$slug;
		$active = $builtIn ? true : is_link($linkPath);
		if (!$builtIn && $active) {
			$this->validator->resolveSymlinkTarget($linkPath, $this->loader->getInstalledPath());
		}

		$installInfo = $plugin['installInfo'];
		$primaryConflict = $this->pluginManager->getPrimaryCategoryConflict($manifest);

		return [
			'manifest' => true,
			'bundle' => true,
			'primaryCategory' => null === $primaryConflict,
			'active' => $active,
			'checksum' => null !== $installInfo ? ($installInfo->checksum ?? 'not recorded') : 'not recorded',
			'signature' => null !== $installInfo ? ($installInfo->signature ?? 'not recorded') : 'not recorded',
		];
	}

	private function requireInstalled(string $slug): void
	{
		if (!isset($this->pluginManager->getInstalled()[$slug])) {
			throw new PluginNotFoundException(sprintf('Plugin "%s" is not installed.', $slug));
		}
	}
}
