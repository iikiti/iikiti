<?php

declare(strict_types=1);

namespace iikiti\Extension\DamEnrichment\EventSubscriber;

use Doctrine\ORM\Event\PreRemoveEventArgs;
use iikiti\CMS\Entity\Workflow\WorkflowInstance;
use iikiti\CMS\Event\DigitalAssetEvent;
use iikiti\CMS\Event\DigitalAssetEvents;
use iikiti\Extension\DamEnrichment\Entity\DamEnrichmentProposal;
use iikiti\Extension\DamEnrichment\Repository\DamEnrichmentProposalRepository;
use iikiti\Extension\DamEnrichment\Service\DamEnrichmentProposalManager;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Keeps `dam_enrichment_proposals` synchronized when assets are deleted or
 * replaced, and prevents orphaned `pending` proposals when core asset
 * reprocessing removes {@see WorkflowInstance} rows directly.
 */
final class AssetLifecycleCleanupSubscriber implements EventSubscriberInterface
{
	public function __construct(
		private readonly DamEnrichmentProposalRepository $proposals,
		private readonly DamEnrichmentProposalManager $proposalManager,
	) {
	}

	public static function getSubscribedEvents(): array
	{
		return [
			DigitalAssetEvents::DELETED => 'onAssetDeleted',
			DigitalAssetEvents::REPLACED => 'onAssetReplaced',
		];
	}

	public function onAssetDeleted(DigitalAssetEvent $event): void
	{
		$assetId = $event->getAsset()->getId();
		if (null === $assetId) {
			return;
		}

		$this->proposalManager->supersedePendingForAsset($assetId, 'Target digital asset was deleted.');
	}

	public function onAssetReplaced(DigitalAssetEvent $event): void
	{
		$assetId = $event->getAsset()->getId();
		if (null === $assetId) {
			return;
		}

		$this->proposalManager->supersedePendingForAsset($assetId, 'Target digital asset file was replaced.');
	}

	public function preRemove(PreRemoveEventArgs $args): void
	{
		$entity = $args->getObject();
		if (!$entity instanceof WorkflowInstance || null === $entity->getId()) {
			return;
		}

		$proposal = $this->proposals->findByWorkflowInstanceId($entity->getId());
		if (!$proposal instanceof DamEnrichmentProposal) {
			return;
		}

		if ($proposal->isPending()) {
			$proposal->markSuperseded();
		}
		$proposal->setWorkflowInstanceId(null);

		$em = $args->getObjectManager();
		$uow = $em->getUnitOfWork();
		if ($uow->isInIdentityMap($proposal)) {
			$uow->recomputeSingleEntityChangeSet($em->getClassMetadata(DamEnrichmentProposal::class), $proposal);
		}
	}
}
