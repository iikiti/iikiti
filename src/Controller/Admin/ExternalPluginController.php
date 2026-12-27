<?php

declare(strict_types=1);

namespace iikiti\CMS\Controller\Admin;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Entity\Plugin\ExternalPluginSource;
use iikiti\CMS\Plugin\Exception\PluginActionConflictException;
use iikiti\CMS\Plugin\Exception\PluginContainerRebuildException;
use iikiti\CMS\Plugin\Exception\PluginException;
use iikiti\CMS\Plugin\Exception\PluginNotFoundException;
use iikiti\CMS\Plugin\Exception\PluginPrimaryCategoryConflictException;
use iikiti\CMS\Plugin\Exception\SecurityViolationException;
use iikiti\CMS\Plugin\External\Archive\ArchiveUploadExternalPluginProvider;
use iikiti\CMS\Plugin\External\Archive\StagedArchiveManager;
use iikiti\CMS\Plugin\External\Batch\ExternalPluginUpdateCheckHandler;
use iikiti\CMS\Plugin\External\ExternalPluginCredentialStore;
use iikiti\CMS\Plugin\External\ExternalPluginSourceRegistry;
use iikiti\CMS\Plugin\External\ExternalPluginWarning;
use iikiti\CMS\Plugin\External\Git\GitExternalPluginProvider;
use iikiti\CMS\Plugin\External\Model\ExternalAuthType;
use iikiti\CMS\Plugin\External\Model\ExternalSourceCredentials;
use iikiti\CMS\Plugin\Marketplace\PluginInstallPreviewService;
use iikiti\CMS\Plugin\PluginManager;
use iikiti\CMS\Plugin\PluginPackage;
use iikiti\CMS\Repository\Plugin\ExternalPluginSourceRepository;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\CMS\Security\SudoModeGuard;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Global-admin REST API for installing, configuring, and checking updates for
 * custom-built and third-party plugins outside the iikiti store.
 */
#[Route('/api/admin/plugins/external')]
#[IsGranted('ROLE_ADMIN')]
final class ExternalPluginController extends AbstractController
{
	public function __construct(
		private readonly ExternalPluginSourceRegistry $providerRegistry,
		private readonly ExternalPluginSourceRepository $sourceRepository,
		private readonly ExternalPluginCredentialStore $credentialStore,
		private readonly StagedArchiveManager $stagedArchiveManager,
		private readonly PluginInstallPreviewService $previewService,
		private readonly PluginManager $pluginManager,
		private readonly ExternalPluginUpdateCheckHandler $updateCheckHandler,
		private readonly EntityManagerInterface $entityManager,
		private readonly AuditRecorder $auditRecorder,
		private readonly SiteAccessPolicy $siteAccessPolicy,
		private readonly SudoModeGuard $sudoMode,
		#[Autowire('%iikiti.plugin.allow_external_sources%')]
		private readonly bool $allowExternalSources = false,
		#[Autowire('%kernel.debug%')]
		private readonly bool $debug = false,
	) {
	}

	#[Route('/config', name: 'api_admin_plugins_external_config', methods: ['GET'])]
	public function config(): JsonResponse
	{
		$this->requireGlobalAdmin();

		return $this->jsonNoStore([
			'success' => true,
			'externalSourcesEnabled' => $this->allowExternalSources,
			'warning' => ExternalPluginWarning::toArray(),
		]);
	}

	#[Route('/upload', name: 'api_admin_plugins_external_upload', methods: ['POST'])]
	public function upload(Request $request): JsonResponse
	{
		$user = $this->requireGlobalAdmin();
		$this->sudoMode->requireRecentAuthentication();

		if (!$this->allowExternalSources) {
			return $this->jsonNoStore([
				'success' => false,
				'message' => 'External/custom plugins are disabled. Set PLUGIN_ALLOW_EXTERNAL_SOURCES=true to enable them.',
			], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		$file = $request->files->get('archive');
		if (!$file instanceof UploadedFile || !$file->isValid()) {
			return $this->jsonNoStore([
				'success' => false,
				'message' => 'A valid .zip archive upload in field "archive" is required.',
			], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		$mode = (string) $request->request->get('mode', 'install');
		if (!in_array($mode, ['install', 'update'], true)) {
			$mode = 'install';
		}
		$expectedSlug = $request->request->get('slug');
		$expectedSlug = is_string($expectedSlug) && '' !== trim($expectedSlug) ? trim($expectedSlug) : null;

		$staged = null;
		try {
			$staged = $this->stagedArchiveManager->stageFile(
				$file->getPathname(),
				$file->getClientOriginalName(),
				(string) $user->getId(),
			);

			$preview = $this->previewService->previewExternal(
				providerKey: ArchiveUploadExternalPluginProvider::KEY,
				sourceConfig: [
					'stagedUploadId' => $staged['id'],
					'actorUserId' => (string) $user->getId(),
				],
				credentials: null,
				siteIds: [],
				activate: true,
				mode: $mode,
				expectedSlug: $expectedSlug,
			);

			return $this->jsonNoStore([
				'success' => true,
				'message' => 'Archive uploaded and preview ready.',
				'stagedUploadId' => $staged['id'],
				'expectedChecksum' => $preview['expectedChecksum'] ?? $staged['checksum'],
				'expiresAt' => $staged['expiresAt'],
				'warning' => ExternalPluginWarning::toArray(),
				'preview' => $preview,
			]);
		} catch (PluginException $exception) {
			if (null !== $staged) {
				$this->stagedArchiveManager->remove($staged['id']);
			}

			return $this->errorResponse($exception);
		}
	}

	#[Route('/preview', name: 'api_admin_plugins_external_preview', methods: ['POST'])]
	public function preview(Request $request): JsonResponse
	{
		$user = $this->requireGlobalAdmin();
		$this->sudoMode->requireRecentAuthentication();

		if (!$this->allowExternalSources) {
			return $this->jsonNoStore([
				'success' => false,
				'message' => 'External/custom plugins are disabled. Set PLUGIN_ALLOW_EXTERNAL_SOURCES=true to enable them.',
			], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		$data = $this->decodeJson($request);
		if (null === $data) {
			return $this->jsonNoStore(['success' => false, 'message' => 'Invalid JSON request body.'], Response::HTTP_BAD_REQUEST);
		}

		$providerKey = isset($data['provider']) && is_string($data['provider']) ? trim($data['provider']) : GitExternalPluginProvider::KEY;
		$mode = isset($data['mode']) && is_string($data['mode']) ? trim($data['mode']) : 'install';
		$activate = (bool) ($data['activate'] ?? true);
		$siteIds = is_array($data['sites'] ?? null) ? array_values(array_map('strval', $data['sites'])) : [];
		$expectedSlug = isset($data['slug']) && is_string($data['slug']) && '' !== trim($data['slug']) ? trim($data['slug']) : null;
		$requestedRef = isset($data['requestedRef']) && is_string($data['requestedRef']) && '' !== trim($data['requestedRef']) ? trim($data['requestedRef']) : null;

		$sourceConfig = is_array($data['source'] ?? null) ? $data['source'] : $data;
		$sourceConfig['actorUserId'] = (string) $user->getId();

		try {
			$credentials = $this->parseCredentials($data['credentials'] ?? null, $sourceConfig['authType'] ?? null);
			$preview = $this->previewService->previewExternal(
				providerKey: $providerKey,
				sourceConfig: $sourceConfig,
				credentials: $credentials,
				siteIds: $siteIds,
				activate: $activate,
				mode: $mode,
				expectedSlug: $expectedSlug,
				requestedRef: $requestedRef,
			);

			return $this->jsonNoStore([
				'success' => true,
				'message' => 'External plugin preview ready.',
				'result' => $preview,
			]);
		} catch (PluginException $exception) {
			return $this->errorResponse($exception);
		}
	}

	#[Route('/install', name: 'api_admin_plugins_external_install', methods: ['POST'])]
	public function install(Request $request): JsonResponse
	{
		$user = $this->requireGlobalAdmin();
		$this->sudoMode->requireRecentAuthentication();

		if (!$this->allowExternalSources) {
			return $this->jsonNoStore([
				'success' => false,
				'message' => 'External/custom plugins are disabled. Set PLUGIN_ALLOW_EXTERNAL_SOURCES=true to enable them.',
			], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		$data = $this->decodeJson($request);
		if (null === $data) {
			return $this->jsonNoStore(['success' => false, 'message' => 'Invalid JSON request body.'], Response::HTTP_BAD_REQUEST);
		}

		if (true !== ($data['acknowledgeSecurityWarning'] ?? false)) {
			return $this->jsonNoStore([
				'success' => false,
				'message' => 'You must explicitly acknowledge the unmonitored external plugin security warning (acknowledgeSecurityWarning: true).',
				'warning' => ExternalPluginWarning::toArray(),
			], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		$expectedChecksum = isset($data['expectedChecksum']) && is_string($data['expectedChecksum']) ? trim($data['expectedChecksum']) : '';
		if ('' === $expectedChecksum) {
			return $this->jsonNoStore([
				'success' => false,
				'message' => 'A previewed package SHA-256 expectedChecksum is required to install or update an external plugin.',
			], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		$mode = isset($data['mode']) && is_string($data['mode']) ? trim($data['mode']) : 'install';
		if (!in_array($mode, ['install', 'update'], true)) {
			return $this->jsonNoStore([
				'success' => false,
				'message' => sprintf('Invalid mode "%s". Expected "install" or "update".', $mode),
			], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		$providerKey = isset($data['provider']) && is_string($data['provider']) ? trim($data['provider']) : GitExternalPluginProvider::KEY;
		$activate = (bool) ($data['activate'] ?? true);
		$forceConflicts = (bool) ($data['forceConflicts'] ?? false);
		$siteIds = is_array($data['sites'] ?? null) && [] !== $data['sites'] ? array_values(array_map('strval', $data['sites'])) : null;
		$requestedRef = isset($data['requestedRef']) && is_string($data['requestedRef']) && '' !== trim($data['requestedRef']) ? trim($data['requestedRef']) : null;

		$sourceConfig = is_array($data['source'] ?? null) ? $data['source'] : $data;
		$sourceConfig['actorUserId'] = (string) $user->getId();
		$stagedUploadId = isset($sourceConfig['stagedUploadId']) && is_string($sourceConfig['stagedUploadId']) ? trim($sourceConfig['stagedUploadId']) : null;

		try {
			$credentials = $this->parseCredentials($data['credentials'] ?? null, $sourceConfig['authType'] ?? null);
			$provider = $this->providerRegistry->get($providerKey);
			$config = $provider->validateConfig($sourceConfig);
			$target = $provider->resolveTarget($config, null, null, $requestedRef, $credentials);
			$package = $provider->fetchPackage($config, $target, $credentials);

			try {
				$this->assertExpectedChecksum($package, $expectedChecksum);

				$now = new \DateTimeImmutable();
				$extMeta = ($package->externalMetadata ?? []) + [
					'warningAcknowledgedAt' => $now->format(\DateTimeInterface::ATOM),
					'warningVersion' => ExternalPluginWarning::WARNING_VERSION,
				];
				$enrichedPackage = new PluginPackage(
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

				if ('update' === $mode) {
					$installedMap = $this->pluginManager->getInstalled();
					if (!isset($installedMap[$enrichedPackage->slug])) {
						throw new PluginNotFoundException(sprintf('Plugin "%s" is not installed.', $enrichedPackage->slug));
					}
					$fromVersion = $installedMap[$enrichedPackage->slug]['manifest']->version;
					$manifest = $this->pluginManager->updatePackage($enrichedPackage, $forceConflicts);
					$activatedSites = null;
					$categoryWarnings = $this->pluginManager->getSecondaryCategoryWarnings($manifest);
					$auditAction = 'external_plugin_updated';
					$auditSummary = sprintf('Updated external plugin "%s" from %s to %s via %s', $manifest->slug, $fromVersion, $manifest->version, $config->provider);
					$responseMessage = sprintf('Updated external plugin %s to %s.', $manifest->name, $manifest->version);
				} else {
					$installed = $this->pluginManager->installAndActivate($enrichedPackage, $activate, $siteIds, $forceConflicts);
					$manifest = $installed['manifest'];
					$activatedSites = $installed['activatedSites'];
					$categoryWarnings = $installed['categoryWarnings'];
					$auditAction = 'external_plugin_installed';
					$auditSummary = sprintf('Installed external plugin "%s" (%s) from %s', $manifest->slug, $manifest->version, $config->provider);
					$responseMessage = sprintf('Installed external plugin %s %s.%s', $manifest->name, $manifest->version, null !== $activatedSites ? sprintf(' Enabled for %d site(s).', $activatedSites) : '');
				}

				$sourceRecord = $this->sourceRepository->findBySlug($manifest->slug) ?? new ExternalPluginSource(
					pluginSlug: $manifest->slug,
					provider: $config->provider,
					trackingMode: $config->trackingMode->value,
					warningVersion: ExternalPluginWarning::WARNING_VERSION,
					warningAcknowledgedBy: $user->getId(),
					warningAcknowledgedAt: $now,
				);
				$sourceRecord->setProvider($config->provider);
				$sourceRecord->setRepoUrl($config->repoUrl);
				$sourceRecord->setGitHostType($config->gitHostType?->value);
				$sourceRecord->setSubpath($config->subpath);
				$sourceRecord->setTrackingMode($config->trackingMode->value);
				$sourceRecord->setTrackedRef($config->trackedRef);
				$sourceRecord->setVersionPolicy($config->versionPolicy->value);
				$sourceRecord->setAllowPrerelease($config->allowPrerelease);
				$sourceRecord->setAuthType($config->authType->value);
				$sourceRecord->setInstalledRef($extMeta['installedRef'] ?? $target->ref);
				$sourceRecord->setInstalledCommitSha($extMeta['installedCommitSha'] ?? $target->commitSha);
				$sourceRecord->clearAvailableUpdate();
				$sourceRecord->acknowledgeWarning(ExternalPluginWarning::WARNING_VERSION, $user->getId());

				$knownHosts = $config->sshKnownHosts ?? ($extMeta['learnedSshKnownHosts'] ?? $target->learnedSshKnownHosts);
				if (null !== $knownHosts && '' !== trim($knownHosts)) {
					$sourceRecord->setSshKnownHosts(trim($knownHosts));
				}

				$this->entityManager->persist($sourceRecord);
				$this->entityManager->flush();

				if (null !== $credentials && ExternalAuthType::None !== $credentials->authType) {
					$this->credentialStore->save($manifest->slug, $credentials);
				}

				// Only remove the staged upload AFTER ownership verification and successful
				// install/update so another admin's upload is never deleted and forceConflicts
				// retries remain possible.
				if (null !== $stagedUploadId && '' !== $stagedUploadId) {
					$this->stagedArchiveManager->remove($stagedUploadId);
				}

				$this->auditRecorder->record(
					summary: $auditSummary,
					action: $auditAction,
					objectType: 'plugin',
					details: [
						'slug' => $manifest->slug,
						'version' => $manifest->version,
						'provider' => $config->provider,
						'repoUrl' => $config->repoUrl,
						'resolvedRef' => $extMeta['installedRef'] ?? $target->ref,
						'resolvedCommitSha' => $extMeta['installedCommitSha'] ?? $target->commitSha,
						'warningVersion' => ExternalPluginWarning::WARNING_VERSION,
						'warningAcknowledged' => true,
					],
				);

				return $this->jsonNoStore([
					'success' => true,
					'message' => $responseMessage,
					'result' => [
						'slug' => $manifest->slug,
						'version' => $manifest->version,
						'activatedSites' => $activatedSites,
						'categoryWarnings' => $categoryWarnings,
						'externalSource' => $sourceRecord->toArray('none' !== $sourceRecord->getAuthType() && $this->credentialStore->has($manifest->slug)),
					],
				]);
			} finally {
				if (is_file($package->filePath)) {
					@unlink($package->filePath);
				}
			}
		} catch (PluginContainerRebuildException $exception) {
			$result = $exception->toResultArray();
			if (!$this->debug) {
				$result['rebuildError'] = null;
			}

			return $this->jsonNoStore([
				'success' => false,
				'error' => $exception->getMessage(),
				'message' => $exception->getMessage(),
				'result' => $result,
			], Response::HTTP_UNPROCESSABLE_ENTITY);
		} catch (PluginException $exception) {
			return $this->errorResponse($exception);
		}
	}

	#[Route('/check-updates', name: 'api_admin_plugins_external_check_updates', methods: ['POST'])]
	public function checkAllUpdates(): JsonResponse
	{
		$this->requireGlobalAdmin();
		$this->sudoMode->requireRecentAuthentication();

		if (!$this->allowExternalSources) {
			return $this->jsonNoStore([
				'success' => false,
				'message' => 'External/custom plugins are disabled. Set PLUGIN_ALLOW_EXTERNAL_SOURCES=true to enable them.',
			], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		$results = $this->updateCheckHandler->checkAllSources(actorType: 'user');

		return $this->jsonNoStore([
			'success' => true,
			'message' => sprintf('Checked %d external plugin source(s).', count($results)),
			'results' => $results,
		]);
	}

	#[Route('/{slug}', name: 'api_admin_plugins_external_get', methods: ['GET'])]
	public function getSource(string $slug): JsonResponse
	{
		$this->requireGlobalAdmin();
		$source = $this->sourceRepository->findBySlug($slug);
		if (!$source instanceof ExternalPluginSource) {
			return $this->jsonNoStore([
				'success' => false,
				'message' => sprintf('No external source record found for plugin "%s".', $slug),
			], Response::HTTP_NOT_FOUND);
		}

		return $this->jsonNoStore([
			'success' => true,
			'externalSourcesEnabled' => $this->allowExternalSources,
			'warning' => ExternalPluginWarning::toArray(),
			'result' => $source->toArray('none' !== $source->getAuthType() && $this->credentialStore->has($slug)),
		]);
	}

	#[Route('/{slug}', name: 'api_admin_plugins_external_update_source', methods: ['PUT'])]
	public function updateSource(string $slug, Request $request): JsonResponse
	{
		$this->requireGlobalAdmin();
		$this->sudoMode->requireRecentAuthentication();

		if (!$this->allowExternalSources) {
			return $this->jsonNoStore([
				'success' => false,
				'message' => 'External/custom plugins are disabled. Set PLUGIN_ALLOW_EXTERNAL_SOURCES=true to enable them.',
			], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		$source = $this->sourceRepository->findBySlug($slug);
		if (!$source instanceof ExternalPluginSource) {
			return $this->jsonNoStore([
				'success' => false,
				'message' => sprintf('No external source record found for plugin "%s".', $slug),
			], Response::HTTP_NOT_FOUND);
		}

		$data = $this->decodeJson($request);
		if (null === $data) {
			return $this->jsonNoStore(['success' => false, 'message' => 'Invalid JSON request body.'], Response::HTTP_BAD_REQUEST);
		}

		try {
			$provider = $this->providerRegistry->get($source->getProvider());
			$clearCredentials = true === ($data['clearCredentials'] ?? false);
			$authType = array_key_exists('authType', $data) ?
				$data['authType'] :
				($clearCredentials ? ExternalAuthType::None->value : $source->getAuthType());

			$candidateConfig = [
				'repoUrl' => $data['repoUrl'] ?? $source->getRepoUrl(),
				'trackingMode' => $data['trackingMode'] ?? $source->getTrackingMode(),
				'trackedRef' => array_key_exists('trackedRef', $data) ? $data['trackedRef'] : $source->getTrackedRef(),
				'versionPolicy' => $data['versionPolicy'] ?? $source->getVersionPolicy(),
				'allowPrerelease' => array_key_exists('allowPrerelease', $data) ? (bool) $data['allowPrerelease'] : $source->isAllowPrerelease(),
				'subpath' => array_key_exists('subpath', $data) ? $data['subpath'] : $source->getSubpath(),
				'authType' => $authType,
				'sshKnownHosts' => array_key_exists('sshKnownHosts', $data) ? $data['sshKnownHosts'] : $source->getSshKnownHosts(),
			];
			$validated = $provider->validateConfig($candidateConfig);

			$source->setRepoUrl($validated->repoUrl);
			$source->setGitHostType($validated->gitHostType?->value);
			$source->setTrackingMode($validated->trackingMode->value);
			$source->setTrackedRef($validated->trackedRef);
			$source->setVersionPolicy($validated->versionPolicy->value);
			$source->setAllowPrerelease($validated->allowPrerelease);
			$source->setSubpath($validated->subpath);
			$source->setAuthType($validated->authType->value);
			$source->setSshKnownHosts($validated->sshKnownHosts);
			$this->entityManager->flush();

			if ($clearCredentials || ExternalAuthType::None === $validated->authType) {
				$this->credentialStore->delete($slug);
			} elseif (isset($data['credentials']) && is_array($data['credentials'])) {
				$credentials = $this->parseCredentials($data['credentials'], $validated->authType->value);
				if (null !== $credentials && ExternalAuthType::None !== $credentials->authType) {
					$this->credentialStore->save($slug, $credentials);
				}
			}

			$this->auditRecorder->record(
				summary: sprintf('Updated external source configuration for plugin "%s"', $slug),
				action: 'external_plugin_source_updated',
				objectType: 'plugin',
				details: [
					'slug' => $slug,
					'provider' => $source->getProvider(),
					'trackingMode' => $source->getTrackingMode(),
					'trackedRef' => $source->getTrackedRef(),
					'versionPolicy' => $source->getVersionPolicy(),
					'allowPrerelease' => $source->isAllowPrerelease(),
					'authType' => $source->getAuthType(),
				],
			);

			return $this->jsonNoStore([
				'success' => true,
				'message' => sprintf('Updated external source configuration for "%s".', $slug),
				'result' => $source->toArray('none' !== $source->getAuthType() && $this->credentialStore->has($slug)),
			]);
		} catch (PluginException $exception) {
			return $this->errorResponse($exception);
		}
	}

	#[Route('/{slug}/check-update', name: 'api_admin_plugins_external_check_single', methods: ['POST'])]
	public function checkSingleUpdate(string $slug): JsonResponse
	{
		$this->requireGlobalAdmin();
		$this->sudoMode->requireRecentAuthentication();

		if (!$this->allowExternalSources) {
			return $this->jsonNoStore([
				'success' => false,
				'message' => 'External/custom plugins are disabled. Set PLUGIN_ALLOW_EXTERNAL_SOURCES=true to enable them.',
			], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		$source = $this->sourceRepository->findBySlug($slug);
		if (!$source instanceof ExternalPluginSource) {
			return $this->jsonNoStore([
				'success' => false,
				'message' => sprintf('No external source record found for plugin "%s".', $slug),
			], Response::HTTP_NOT_FOUND);
		}

		$result = $this->updateCheckHandler->checkSingleSource($source, actorType: 'user');

		return $this->jsonNoStore([
			'success' => true,
			'message' => true === ($result['hasUpdateAvailable'] ?? false) ?
				sprintf('Update available for "%s".', $slug) :
				sprintf('Plugin "%s" is up to date.', $slug),
			'result' => $result,
		]);
	}

	private function jsonNoStore(mixed $data, int $status = Response::HTTP_OK): JsonResponse
	{
		$response = $this->json($data, $status);
		$response->headers->set('Cache-Control', 'private, no-store');

		return $response;
	}

	private function requireGlobalAdmin(): User
	{
		$user = $this->getUser();
		if (!$user instanceof User || !$this->siteAccessPolicy->isGlobalAdmin($user)) {
			throw $this->createAccessDeniedException('Only global administrators can manage external plugins.');
		}

		return $user;
	}

	/**
	 * @return array<string, mixed>|null
	 */
	private function decodeJson(Request $request): ?array
	{
		$content = $request->getContent();
		if ('' === trim($content)) {
			return [];
		}
		try {
			$decoded = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
		} catch (\JsonException) {
			return null;
		}

		return is_array($decoded) ? $decoded : null;
	}

	private function parseCredentials(mixed $raw, mixed $fallbackAuthType): ?ExternalSourceCredentials
	{
		if (!is_array($raw)) {
			return null;
		}
		$authTypeStr = is_string($raw['authType'] ?? null) ? $raw['authType'] : (is_string($fallbackAuthType) ? $fallbackAuthType : 'none');
		$authType = ExternalAuthType::tryFrom($authTypeStr) ?? ExternalAuthType::None;
		if (ExternalAuthType::None === $authType) {
			return null;
		}

		$passphrase = isset($raw['sshPassphrase']) && is_string($raw['sshPassphrase']) && '' !== $raw['sshPassphrase'] ? $raw['sshPassphrase'] : null;
		if (null !== $passphrase) {
			throw new PluginException('Passphrase-protected SSH deploy keys are not supported; use an unencrypted read-only deploy key.');
		}

		return new ExternalSourceCredentials(
			authType: $authType,
			token: isset($raw['token']) && is_string($raw['token']) && '' !== $raw['token'] ? $raw['token'] : null,
			username: isset($raw['username']) && is_string($raw['username']) && '' !== $raw['username'] ? $raw['username'] : null,
			sshPrivateKey: isset($raw['sshPrivateKey']) && is_string($raw['sshPrivateKey']) && '' !== $raw['sshPrivateKey'] ? $raw['sshPrivateKey'] : null,
			sshPassphrase: null,
		);
	}

	private function assertExpectedChecksum(PluginPackage $package, string $expectedChecksum): void
	{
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
			throw new SecurityViolationException('External plugin package checksum does not match the previewed package. Please re-preview before installing.');
		}
	}

	private function errorResponse(PluginException $exception): JsonResponse
	{
		if ($exception instanceof PluginPrimaryCategoryConflictException) {
			return $this->jsonNoStore([
				'success' => false,
				'message' => $exception->getMessage(),
				'conflict' => $exception->toArray(),
			], Response::HTTP_CONFLICT);
		}
		if ($exception instanceof PluginActionConflictException) {
			return $this->jsonNoStore([
				'success' => false,
				'message' => $exception->getMessage(),
				'conflicts' => array_slice($exception->getConflicts(), 0, 32),
			], Response::HTTP_CONFLICT);
		}
		if ($exception instanceof PluginNotFoundException) {
			return $this->jsonNoStore([
				'success' => false,
				'message' => $exception->getMessage(),
			], Response::HTTP_NOT_FOUND);
		}

		return $this->jsonNoStore([
			'success' => false,
			'message' => $exception->getMessage(),
		], Response::HTTP_UNPROCESSABLE_ENTITY);
	}
}
