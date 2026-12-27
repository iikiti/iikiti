<?php

declare(strict_types=1);

namespace iikiti\Extension\Translation\Job;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\Translation\TranslationJobProviderInterface;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\TranslationJob;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\Translation\Service\AiDraftTranslationOrchestrator;
use iikiti\Extension\Translation\Service\TranslatableTargetRegistry;

/**
 * Executes `TranslationJob` requests with `providerKey: 'ai_draft'` using
 * `AiDraftTranslationOrchestrator` (strictly draft-only, intranet fail-closed).
 */
final readonly class AiDraftTranslationJobProvider implements TranslationJobProviderInterface
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private TranslatableTargetRegistry $targetRegistry,
		private AiDraftTranslationOrchestrator $orchestrator,
	) {
	}

	#[\Override]
	public function getKey(): string
	{
		return 'ai_draft';
	}

	#[\Override]
	public function getLabel(): string
	{
		return 'AI Draft Translation (via iikiti-ai-authoring)';
	}

	#[\Override]
	public function supports(?string $sourceLocale, string $targetLocale): bool
	{
		return '' !== trim($targetLocale);
	}

	#[\Override]
	public function dispatch(TranslationJob $job): void
	{
		$site = SiteRegistry::isInitialized() && SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null;
		if (!$site instanceof Site || (int) $site->getId() !== (int) $job->getSiteId()) {
			throw new \LogicException('Site context mismatch while executing AI draft translation job.');
		}

		$objectType = $job->getSourceObjectType() ?? '';
		$objectId = $job->getSourceObjectId() ?? 0;
		$targetLocale = $job->getTargetLocale() ?? '';
		$provider = $this->targetRegistry->get($objectType);
		$object = null !== $provider && $objectId > 0 ? $provider->loadObject((int) $site->getId(), $objectId) : null;
		if (null === $object || '' === $targetLocale) {
			throw new \RuntimeException('Source object or target locale could not be resolved.');
		}

		$actorId = $job->getRequestedById();
		$actor = null !== $actorId && $actorId > 0 ? $this->entityManager->find(User::class, $actorId) : null;
		if (!$actor instanceof User) {
			$actor = new User();
		}

		$sourceLocale = $job->getSourceLocale() ?? ($site->getDefaultLocale()?->getTag() ?? 'en');
		$result = $this->orchestrator->translateObject(
			$site,
			$objectType,
			$object,
			$sourceLocale,
			$targetLocale,
			$actor,
			submitForReview: true,
			actorType: 'system',
		);

		if (!$result['ok']) {
			throw new \RuntimeException($result['error'] ?? 'AI draft translation failed.');
		}

		$job->setStatus(TranslationJob::STATUS_COMPLETED);
		$job->setCompletedAt(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
		$this->entityManager->flush();
	}
}
