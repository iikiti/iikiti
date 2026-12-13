<?php

declare(strict_types=1);

namespace iikiti\Extension\Experiments\Service;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Entity\Object\Page;
use iikiti\Extension\Experiments\Audit\ExperimentsAuditActionProvider;
use iikiti\Extension\Experiments\Entity\Experiment;
use iikiti\Extension\Experiments\Entity\ExperimentVariant;

/**
 * Promotes a winning experiment variant, records winner metadata (and updates the target Page's
 * draft metadata without overwriting live published content), completes the experiment, and audits.
 */
final readonly class PromoteWinnerService
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private ExperimentLifecycleService $lifecycleService,
		private AuditRecorder $auditRecorder,
	) {
	}

	public function promote(Experiment $experiment, ExperimentVariant $winner): void
	{
		if ($winner->getExperiment()->getId() !== $experiment->getId()) {
			throw new \DomainException('Selected variant does not belong to this experiment.');
		}

		$experiment->setWinnerVariantId($winner->getId());
		if (Experiment::STATUS_COMPLETED !== $experiment->getStatus()) {
			$experiment->setStatus(Experiment::STATUS_COMPLETED);
		}

		$draftUpdated = false;
		$targetId = $experiment->getTargetObjectId();
		$payload = $winner->getPayloadJson();
		if (null !== $targetId && $targetId > 0 && [] !== $payload) {
			$page = $this->entityManager->find(Page::class, $targetId);
			if ($page instanceof Page && (int) $page->getSiteId() === $experiment->getSiteId()) {
				$page->setProperty('iikiti_experiment_promoted_draft', [
					'experiment_slug' => $experiment->getSlug(),
					'winner_variant_key' => $winner->getVariantKey(),
					'payload' => $payload,
					'promoted_at' => new \DateTimeImmutable()->format(\DateTimeInterface::ATOM),
				]);
				$draftUpdated = true;
			}
		}

		$this->entityManager->flush();
		$this->lifecycleService->invalidateCaches($experiment);

		$this->auditRecorder->record(
			summary: sprintf('Promoted variant "%s" as winner for experiment "%s"', $winner->getVariantKey(), $experiment->getSlug()),
			action: ExperimentsAuditActionProvider::ACTION_WINNER_PROMOTED,
			objectType: 'experiments',
			objectId: $experiment->getId(),
			details: [
				'slug' => $experiment->getSlug(),
				'winner_variant_id' => $winner->getId(),
				'winner_variant_key' => $winner->getVariantKey(),
				'draft_updated' => $draftUpdated,
			],
			siteId: $experiment->getSiteId(),
		);
	}
}
