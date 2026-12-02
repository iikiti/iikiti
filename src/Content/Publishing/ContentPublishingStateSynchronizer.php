<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Publishing;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\AbstractDigitalAsset;
use iikiti\CMS\Entity\Content\ContentPublishingState;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Workflow\WorkflowInstance;
use iikiti\CMS\Repository\Content\ContentPublishingStateRepository;

/**
 * Synchronizes {@see ContentPublishingState} and the 4 projected columns on
 * {@see DbObject} (`is_published`, `publish_state`, `publish_at`, `unpublish_at`)
 * inside the active workflow transaction.
 */
final readonly class ContentPublishingStateSynchronizer
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private ContentPublishingStateRepository $states,
	) {
	}

	public function getOrCreateState(ContentWorkflowSubject $subject): ContentPublishingState
	{
		$existing = $this->states->findByObjectId($subject->objectId);
		if ($existing instanceof ContentPublishingState) {
			return $existing;
		}

		$isLive = $subject->typeDefinition->publishOnCreate;
		$initialState = $isLive ? 'published' : 'draft';
		if ($subject->object instanceof AbstractDigitalAsset) {
			$isLive = AbstractDigitalAsset::VISIBILITY_PUBLIC === $subject->object->getVisibility();
			$initialState = $subject->object->getPublishState() ?? ($isLive ? 'published' : 'draft');
		} elseif (!$subject->object instanceof Site && null !== $subject->object->isPublished()) {
			$isLive = $subject->object->isPublished();
			$initialState = $subject->object->getPublishState() ?? ($isLive ? 'published' : 'draft');
		}

		$state = new ContentPublishingState(
			$subject->objectId,
			$subject->objectType,
			$subject->getEffectiveSiteId(),
			$initialState,
			$isLive,
		);
		$this->entityManager->persist($state);

		return $state;
	}

	public function syncProjection(ContentWorkflowSubject $subject, ContentPublishingState $state, ?WorkflowInstance $instance = null): void
	{
		if (null !== $instance) {
			$state->setActiveWorkflowInstance($instance);
		}

		// Site and AbstractDigitalAsset keep is_published = NULL so PublishedObjectFilter never interferes.
		if ($subject->object instanceof Site) {
			return;
		}

		if (!$subject->object instanceof AbstractDigitalAsset) {
			$subject->object->setIsPublished($state->isLive());
		}
		$subject->object->setPublishState($state->getLifecycleState());
		$subject->object->setPublishAt($state->getPublishAt());
		$subject->object->setUnpublishAt($state->getUnpublishAt());
		$this->entityManager->persist($subject->object);
	}
}
