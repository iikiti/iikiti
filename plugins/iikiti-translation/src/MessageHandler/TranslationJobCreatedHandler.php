<?php

declare(strict_types=1);

namespace iikiti\Extension\Translation\MessageHandler;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\Translation\TranslationJobProviderRegistry;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\TranslationJob;
use iikiti\CMS\Message\TranslationJobCreatedMessage;
use iikiti\CMS\Pipeline\Runtime\AsyncPipelineDispatcher;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Object\TranslationJobRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Single-executor async handler for `TranslationJobCreatedMessage`.
 * Enforces site-bypass lookup, strict `STATUS_PENDING` idempotency, plugin
 * activation, and `SiteRegistry::pushSite()` / `popSite()` worker scoping.
 */
#[AsMessageHandler]
final readonly class TranslationJobCreatedHandler
{
	private const PLUGIN_SLUG = 'iikiti-translation';

	public function __construct(
		private EntityManagerInterface $entityManager,
		private TranslationJobRepository $jobs,
		private TranslationJobProviderRegistry $providerRegistry,
		private PluginActivationChecker $activationChecker,
		private ?AsyncPipelineDispatcher $pipelineDispatcher = null,
	) {
	}

	public function __invoke(TranslationJobCreatedMessage $message): void
	{
		$job = $this->jobs->find($message->jobId, null, null, ['filterBySite' => false]);
		if (!$job instanceof TranslationJob) {
			return;
		}
		if ((int) $job->getSiteId() !== $message->siteId) {
			return;
		}
		// Strict idempotency guard: only execute pending jobs (never re-run in_progress/cancelled/completed).
		if (TranslationJob::STATUS_PENDING !== $job->getStatus()) {
			return;
		}

		$site = $this->entityManager->find(Site::class, $message->siteId);
		if (!$site instanceof Site || !$this->activationChecker->isActiveForSite(self::PLUGIN_SLUG, $site)) {
			return;
		}

		$providerKey = $job->getProviderKey() ?? $message->providerKey;
		if (null === $providerKey || '' === $providerKey) {
			return;
		}

		$provider = $this->providerRegistry->get($providerKey);
		if (null === $provider) {
			$job->setStatus(TranslationJob::STATUS_FAILED);
			$job->setError(sprintf('Translation provider "%s" is not registered.', $providerKey));
			$job->setCompletedAt(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
			$this->entityManager->flush();

			return;
		}

		$job->setStatus(TranslationJob::STATUS_IN_PROGRESS);
		$this->entityManager->flush();

		SiteRegistry::pushSite($site);
		try {
			$provider->dispatch($job);
		} catch (\Throwable $e) {
			$job->setStatus(TranslationJob::STATUS_FAILED);
			$job->setError(mb_substr($e->getMessage(), 0, 1000, 'UTF-8'));
			$job->setCompletedAt(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
			$this->entityManager->flush();

			return;
		} finally {
			SiteRegistry::popSite();
		}

		if (TranslationJob::STATUS_COMPLETED === $job->getStatus()) {
			$this->pipelineDispatcher?->dispatch(
				$message->siteId,
				'translation.job_completed',
				[
					'site_id' => $message->siteId,
					'job_id' => (int) $job->getId(),
					'object_type' => (string) $job->getSourceObjectType(),
					'object_id' => (int) $job->getSourceObjectId(),
					'target_locale' => (string) $job->getTargetLocale(),
					'provider_key' => $providerKey,
				],
			);
		}
	}
}
