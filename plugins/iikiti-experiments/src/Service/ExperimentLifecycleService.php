<?php

declare(strict_types=1);

namespace iikiti\Extension\Experiments\Service;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Cache\Edge\CacheTagInvalidator;
use iikiti\CMS\Cache\Tag\CacheTag;
use iikiti\Extension\Experiments\Audit\ExperimentsAuditActionProvider;
use iikiti\Extension\Experiments\Entity\Experiment;
use iikiti\Extension\Experiments\Repository\ExperimentRepository;

/**
 * Manages validated experiment lifecycle transitions, cache invalidation, and audit logging.
 */
final readonly class ExperimentLifecycleService
{
	/** @var array<string, list<string>> */
	private const array ALLOWED_TRANSITIONS = [
		Experiment::STATUS_DRAFT => [Experiment::STATUS_SCHEDULED, Experiment::STATUS_RUNNING, Experiment::STATUS_ARCHIVED],
		Experiment::STATUS_SCHEDULED => [Experiment::STATUS_RUNNING, Experiment::STATUS_PAUSED, Experiment::STATUS_ARCHIVED],
		Experiment::STATUS_RUNNING => [Experiment::STATUS_PAUSED, Experiment::STATUS_COMPLETED],
		Experiment::STATUS_PAUSED => [Experiment::STATUS_RUNNING, Experiment::STATUS_COMPLETED, Experiment::STATUS_ARCHIVED],
		Experiment::STATUS_COMPLETED => [Experiment::STATUS_ARCHIVED],
		Experiment::STATUS_ARCHIVED => [],
	];

	public function __construct(
		private EntityManagerInterface $entityManager,
		private ExperimentRepository $repository,
		private AuditRecorder $auditRecorder,
		private ?CacheTagInvalidator $cacheInvalidator = null,
		private ?CacheTag $cacheTag = null,
	) {
	}

	public function transition(Experiment $experiment, string $targetStatus, string $actorType = 'user'): void
	{
		$current = $experiment->getStatus();
		$allowed = self::ALLOWED_TRANSITIONS[$current] ?? [];
		if (!in_array($targetStatus, $allowed, true)) {
			throw new \DomainException(sprintf('Cannot transition experiment "%s" from "%s" to "%s".', $experiment->getSlug(), $current, $targetStatus));
		}

		if (in_array($targetStatus, [Experiment::STATUS_RUNNING, Experiment::STATUS_SCHEDULED], true)) {
			$this->assertReadyToRun($experiment);
		}

		$experiment->setStatus($targetStatus);
		$this->entityManager->flush();
		$this->invalidateCaches($experiment);

		$this->auditRecorder->record(
			summary: sprintf('Transitioned experiment "%s" from %s to %s', $experiment->getSlug(), $current, $targetStatus),
			action: ExperimentsAuditActionProvider::ACTION_STATUS_CHANGED,
			objectType: 'experiments',
			objectId: $experiment->getId(),
			details: ['from' => $current, 'to' => $targetStatus, 'slug' => $experiment->getSlug()],
			actorType: $actorType,
			siteId: $experiment->getSiteId(),
		);
	}

	public function assertReadyToRun(Experiment $experiment): void
	{
		$variants = $experiment->getVariants();
		if ($variants->count() < 2) {
			throw new \DomainException('An experiment requires at least 2 variants before starting.');
		}

		$controlCount = 0;
		$totalWeight = 0;
		foreach ($variants as $variant) {
			if ($variant->isControl()) {
				++$controlCount;
			}
			$totalWeight += $variant->getWeightBps();
		}

		if (1 !== $controlCount) {
			throw new \DomainException('An experiment must have exactly one control variant.');
		}

		if (Experiment::KIND_AB_TEST === $experiment->getKind() && DeterministicBucketer::BASIS_POINTS !== $totalWeight) {
			throw new \DomainException(sprintf('A/B test variant weights must sum to 10000 bps (100%%); got %d.', $totalWeight));
		}
	}

	public function invalidateCaches(Experiment $experiment): void
	{
		$siteId = $experiment->getSiteId();
		$this->repository->invalidateSiteCache($siteId);

		if (null !== $this->cacheInvalidator && null !== $this->cacheTag) {
			$tags = [$this->cacheTag->site($siteId)];
			if (null !== $experiment->getTargetObjectId()) {
				$tags[] = $this->cacheTag->object($experiment->getTargetObjectId());
			}
			$this->cacheInvalidator->invalidate($siteId, $tags);
		}
	}
}
