<?php

declare(strict_types=1);

namespace iikiti\CMS\Plugin\External\Batch;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Batch\BatchMessage;
use iikiti\CMS\Batch\BatchMessageContext;
use iikiti\CMS\Batch\BatchMessageHandlerInterface;
use iikiti\CMS\Entity\Plugin\ExternalPluginSource;
use iikiti\CMS\Plugin\External\Archive\StagedArchiveManager;
use iikiti\CMS\Plugin\External\ExternalPluginCredentialStore;
use iikiti\CMS\Plugin\External\ExternalPluginSourceRegistry;
use iikiti\CMS\Plugin\External\Model\ExternalAuthType;
use iikiti\CMS\Plugin\External\Model\ExternalGitHostType;
use iikiti\CMS\Plugin\External\Model\ExternalSourceConfig;
use iikiti\CMS\Plugin\External\Model\ExternalTrackingMode;
use iikiti\CMS\Plugin\External\Model\ExternalVersionPolicy;
use iikiti\CMS\Plugin\PluginManager;
use iikiti\CMS\Repository\Plugin\ExternalPluginSourceRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Checks tracked external plugins for available updates without auto-applying
 * them, and prunes expired staged ZIP archive uploads.
 */
final readonly class ExternalPluginUpdateCheckHandler implements BatchMessageHandlerInterface
{
	public const TYPE = 'plugin.external.update_check';

	public function __construct(
		private ExternalPluginSourceRepository $sourceRepository,
		private ExternalPluginSourceRegistry $providerRegistry,
		private ExternalPluginCredentialStore $credentialStore,
		private PluginManager $pluginManager,
		private StagedArchiveManager $stagedArchiveManager,
		private EntityManagerInterface $entityManager,
		private EventDispatcherInterface $eventDispatcher,
		private AuditRecorder $auditRecorder,
		private ?LoggerInterface $logger = null,
		#[Autowire('%iikiti.plugin.allow_external_sources%')]
		private bool $allowExternalSources = false,
	) {
	}

	#[\Override]
	public function getType(): string
	{
		return self::TYPE;
	}

	#[\Override]
	public function handle(BatchMessage $message, BatchMessageContext $context): void
	{
		$this->stagedArchiveManager->pruneExpired();

		if (!$this->allowExternalSources) {
			return;
		}

		$slug = $message->payload['slug'] ?? null;
		if (is_string($slug) && '' !== $slug) {
			$source = $this->sourceRepository->findBySlug($slug);
			if ($source instanceof ExternalPluginSource) {
				$this->checkSingleSource($source, actorType: 'system');
			}

			return;
		}

		$this->checkAllSources(actorType: 'system');
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	public function checkAllSources(string $actorType = 'user'): array
	{
		if (!$this->allowExternalSources) {
			return [];
		}

		$results = [];
		foreach ($this->sourceRepository->findAllWithUpdateChecking() as $source) {
			$results[] = $this->checkSingleSource($source, $actorType);
		}

		return $results;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function checkSingleSource(ExternalPluginSource $source, string $actorType = 'user'): array
	{
		if (!$this->allowExternalSources) {
			return $source->toArray($this->credentialStore->has($source->getPluginSlug()));
		}

		$slug = $source->getPluginSlug();
		if (!$this->providerRegistry->has($source->getProvider())) {
			$source->recordUpdateCheck(null, null, null, null, null, sprintf('Unknown external provider "%s".', $source->getProvider()));
			$this->entityManager->flush();

			return $source->toArray($this->credentialStore->has($slug));
		}

		$provider = $this->providerRegistry->get($source->getProvider());
		if (!$provider->supportsUpdateChecking()) {
			return $source->toArray($this->credentialStore->has($slug));
		}

		$installed = $this->pluginManager->getInstalled();
		$currentVersion = isset($installed[$slug]) ? $installed[$slug]['manifest']->version : '0.0.0';
		$previousVersion = $source->getLatestAvailableVersion();
		$previousSha = $source->getLatestAvailableCommitSha();

		$credentials = $this->credentialStore->get($slug);
		$config = new ExternalSourceConfig(
			provider: $source->getProvider(),
			trackingMode: ExternalTrackingMode::tryFrom($source->getTrackingMode()) ?? ExternalTrackingMode::Tag,
			versionPolicy: ExternalVersionPolicy::tryFrom($source->getVersionPolicy()) ?? ExternalVersionPolicy::ExcludeMajor,
			allowPrerelease: $source->isAllowPrerelease(),
			repoUrl: $source->getRepoUrl(),
			gitHostType: null !== $source->getGitHostType() ? ExternalGitHostType::tryFrom($source->getGitHostType()) : null,
			subpath: $source->getSubpath(),
			trackedRef: $source->getTrackedRef(),
			authType: ExternalAuthType::tryFrom($source->getAuthType()) ?? ExternalAuthType::None,
			sshKnownHosts: $source->getSshKnownHosts(),
			expectedSlug: $slug,
		);

		try {
			$info = $provider->checkForUpdate($config, $currentVersion, $source->getInstalledCommitSha(), $credentials);
			if (null !== $info?->learnedSshKnownHosts && (null === $source->getSshKnownHosts() || '' === trim($source->getSshKnownHosts()))) {
				$source->setSshKnownHosts($info->learnedSshKnownHosts);
			}

			if (null !== $info && $info->updateAvailable) {
				$source->recordUpdateCheck(
					$info->availableVersion,
					$info->availableRef,
					$info->availableCommitSha,
					$info->releaseNotes,
					$info->blockedMajorVersion,
					null,
				);
			} else {
				$source->recordUpdateCheck(
					null,
					null,
					null,
					null,
					$info?->blockedMajorVersion,
					null,
				);
			}
			$this->entityManager->flush();

			$this->auditRecorder->record(
				summary: sprintf('Checked external plugin "%s" for updates', $slug),
				action: 'external_plugin_update_checked',
				objectType: 'plugin',
				details: [
					'slug' => $slug,
					'provider' => $source->getProvider(),
					'updateAvailable' => $source->hasUpdateAvailable(),
					'availableVersion' => $source->getLatestAvailableVersion(),
					'blockedMajorVersion' => $source->getBlockedMajorVersion(),
				],
				actorType: $actorType,
			);

			$isNewUpdate = $source->hasUpdateAvailable() && (
				$source->getLatestAvailableVersion() !== $previousVersion ||
				$source->getLatestAvailableCommitSha() !== $previousSha
			);
			if ($isNewUpdate) {
				$this->eventDispatcher->dispatch(new ExternalPluginUpdateAvailableEvent(
					slug: $slug,
					currentVersion: $currentVersion,
					availableVersion: $source->getLatestAvailableVersion(),
					availableRef: $source->getLatestAvailableRef(),
					availableCommitSha: $source->getLatestAvailableCommitSha(),
					provider: $source->getProvider(),
					repoUrl: $source->getRepoUrl(),
					blockedMajorVersion: $source->getBlockedMajorVersion(),
				));
			}
		} catch (\Throwable $exception) {
			$error = $exception->getMessage();
			if (null !== $credentials) {
				$error = $credentials->scrub($error);
			}
			$this->logger?->warning('External plugin update check failed for "{slug}": {error}', [
				'slug' => $slug,
				'error' => $error,
			]);
			$source->recordUpdateCheck(
				$source->getLatestAvailableVersion(),
				$source->getLatestAvailableRef(),
				$source->getLatestAvailableCommitSha(),
				$source->getLatestReleaseNotes(),
				$source->getBlockedMajorVersion(),
				$error,
			);
			$this->entityManager->flush();
		}

		return $source->toArray($this->credentialStore->has($slug));
	}
}
