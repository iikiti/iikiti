<?php

declare(strict_types=1);

namespace iikiti\CMS\Event\Subscriber;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Events;
use iikiti\CMS\Content\Reference\EntityReferenceIndexer;
use iikiti\CMS\Content\Reference\EntityReferenceTypeAliases;
use iikiti\CMS\Content\Reference\ReferenceContributorRegistry;
use iikiti\CMS\Entity\Content\ContentPublishingState;
use iikiti\CMS\Entity\ObjectProperty;
use iikiti\CMS\Event\PagePathsChangedEvent;
use iikiti\CMS\Repository\EntityReferenceRepository;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Keeps `entity_references` synchronized on entity mutations, deletions,
 * publishing state transitions, and page path changes without hardcoding
 * optional plugin entity classes in core.
 */
#[AsDoctrineListener(Events::onFlush)]
#[AsDoctrineListener(Events::postFlush)]
#[AsDoctrineListener(Events::onClear)]
final class EntityReferenceSyncSubscriber implements ResetInterface
{
	/** @var array<string, array{sourceType: string, sourceId: string, siteId: int, entity: ?object}> */
	private array $pendingReindex = [];

	/** @var array<string, array{sourceType: string, sourceId: string, siteId: int}> */
	private array $pendingDeletes = [];

	/** @var array<string, array{targetType: string, targetId: string, siteId: int, reason: string, allSites: bool}> */
	private array $pendingBroken = [];

	/** @var array<string, array{targetType: string, targetId: string, siteId: int, allSites: bool}> */
	private array $pendingRestored = [];

	private bool $processing = false;

	public function __construct(
		private readonly EntityReferenceIndexer $indexer,
		private readonly ReferenceContributorRegistry $registry,
		private readonly EntityReferenceRepository $repository,
	) {
	}

	public function onClear(): void
	{
		$this->reset();
	}

	public function reset(): void
	{
		$this->pendingReindex = [];
		$this->pendingDeletes = [];
		$this->pendingBroken = [];
		$this->pendingRestored = [];
		$this->processing = false;
	}

	public function onFlush(OnFlushEventArgs $args): void
	{
		if ($this->processing) {
			return;
		}

		// Append to queues (never reset at the start of onFlush) so multiple
		// flushes within the same request never drop pending index updates.
		$uow = $args->getObjectManager()->getUnitOfWork();

		foreach ($uow->getScheduledEntityInsertions() as $entity) {
			if ($entity instanceof ContentPublishingState && !$entity->isLive()) {
				$this->queuePublishingStateChange($entity, ['isLive' => [true, false]]);
				continue;
			}
			$this->queueEntityForReindex($entity);
		}

		foreach ($uow->getScheduledEntityUpdates() as $entity) {
			if ($entity instanceof ContentPublishingState) {
				$changeSet = $uow->getEntityChangeSet($entity);
				$this->queuePublishingStateChange($entity, $changeSet);
				continue;
			}
			$changeSet = $uow->getEntityChangeSet($entity);
			$this->queueNonPublishingStatusChange($entity, $changeSet);
			$this->queueEntityForReindex($entity);
		}

		foreach ($uow->getScheduledEntityDeletions() as $entity) {
			if ($entity instanceof ObjectProperty) {
				$owner = $entity->getObject();
				if (null !== $owner) {
					$this->queueEntityForReindex($owner);
				}
				continue;
			}
			$resolved = $this->registry->resolveEntitySource($entity);
			if (null === $resolved) {
				continue;
			}
			$key = $resolved['sourceType'].':'.$resolved['sourceId'];
			$this->pendingDeletes[$key] = $resolved;
			unset($this->pendingReindex[$key]);
			$this->pendingBroken[$key] = [
				'targetType' => $resolved['sourceType'],
				'targetId' => $resolved['sourceId'],
				'siteId' => $resolved['siteId'],
				'reason' => 'target_deleted',
				'allSites' => 0 === $resolved['siteId'],
			];
		}
	}

	public function postFlush(PostFlushEventArgs $args): void
	{
		if ($this->processing) {
			return;
		}
		if ([] === $this->pendingReindex && [] === $this->pendingDeletes && [] === $this->pendingBroken && [] === $this->pendingRestored) {
			return;
		}

		$reindex = $this->pendingReindex;
		$deletes = $this->pendingDeletes;
		$broken = $this->pendingBroken;
		$restored = $this->pendingRestored;

		$this->pendingReindex = [];
		$this->pendingDeletes = [];
		$this->pendingBroken = [];
		$this->pendingRestored = [];

		$this->processing = true;
		try {
			foreach ($deletes as $item) {
				$this->indexer->deleteSource($item['sourceType'], $item['sourceId']);
			}
			foreach ($broken as $item) {
				$this->indexer->markTargetBroken(
					$item['targetType'],
					$item['targetId'],
					$item['siteId'],
					$item['reason'],
					allSites: $item['allSites'],
				);
			}
			foreach ($restored as $item) {
				$this->indexer->markTargetRestored(
					$item['targetType'],
					$item['targetId'],
					$item['siteId'],
					allSites: $item['allSites'],
				);
			}
			foreach ($reindex as $key => $item) {
				if (isset($deletes[$key])) {
					continue;
				}
				$this->indexer->reindexSource($item['sourceType'], $item['sourceId'], $item['siteId'], $item['entity']);
			}
		} finally {
			$this->processing = false;
		}
	}

	#[AsEventListener(event: PagePathsChangedEvent::class)]
	public function onPagePathsChanged(PagePathsChangedEvent $event): void
	{
		foreach ($event->changes as $change) {
			$oldPath = ltrim(trim($change['oldPath']), '/');
			$newPath = ltrim(trim($change['newPath']), '/');
			if ('' === $oldPath || $oldPath === $newPath) {
				continue;
			}

			$edges = $this->repository->findByTargetKey($oldPath, $event->siteId);
			if ([] === $edges) {
				continue;
			}

			// Mark ONLY path-keyed edges matching the old URL path; ID-based
			// edges (`parent`, `menu_item`, `relation_field`, etc.) stay intact.
			$this->repository->markTargetKeyBroken('page', $oldPath, $event->siteId, 'path_changed');
		}
	}

	/**
	 * @param array<string, mixed> $changeSet
	 */
	private function queueNonPublishingStatusChange(object $entity, array $changeSet): void
	{
		$resolved = $this->registry->resolveEntitySource($entity);
		if (null === $resolved) {
			return;
		}
		$key = $resolved['sourceType'].':'.$resolved['sourceId'];

		if (isset($changeSet['enabled']) && is_array($changeSet['enabled']) && isset($changeSet['enabled'][1])) {
			if ((bool) $changeSet['enabled'][1]) {
				$this->pendingRestored[$key] = [
					'targetType' => $resolved['sourceType'],
					'targetId' => $resolved['sourceId'],
					'siteId' => $resolved['siteId'],
					'allSites' => 0 === $resolved['siteId'],
				];
			} else {
				$this->pendingBroken[$key] = [
					'targetType' => $resolved['sourceType'],
					'targetId' => $resolved['sourceId'],
					'siteId' => $resolved['siteId'],
					'reason' => 'target_disabled',
					'allSites' => 0 === $resolved['siteId'],
				];
			}
		} elseif (isset($changeSet['status']) && is_array($changeSet['status']) && is_string($changeSet['status'][1] ?? null)) {
			$next = strtolower($changeSet['status'][1]);
			if ('active' === $next || 'published' === $next) {
				$this->pendingRestored[$key] = [
					'targetType' => $resolved['sourceType'],
					'targetId' => $resolved['sourceId'],
					'siteId' => $resolved['siteId'],
					'allSites' => 0 === $resolved['siteId'],
				];
			} elseif (in_array($next, ['paused', 'archived', 'disabled', 'draft'], true)) {
				$this->pendingBroken[$key] = [
					'targetType' => $resolved['sourceType'],
					'targetId' => $resolved['sourceId'],
					'siteId' => $resolved['siteId'],
					'reason' => 'archived' === $next ? 'target_archived' : 'target_disabled',
					'allSites' => 0 === $resolved['siteId'],
				];
			}
		}
	}

	private function queueEntityForReindex(object $entity): void
	{
		if ($entity instanceof ObjectProperty) {
			$owner = $entity->getObject();
			if (null !== $owner) {
				$this->queueEntityForReindex($owner);
			}

			return;
		}

		$resolved = $this->registry->resolveEntitySource($entity);
		if (null === $resolved) {
			return;
		}

		$key = $resolved['sourceType'].':'.$resolved['sourceId'];
		$this->pendingReindex[$key] = [
			'sourceType' => $resolved['sourceType'],
			'sourceId' => $resolved['sourceId'],
			'siteId' => $resolved['siteId'],
			'entity' => $entity,
		];
	}

	/**
	 * @param array<string, mixed> $changeSet
	 */
	private function queuePublishingStateChange(ContentPublishingState $state, array $changeSet): void
	{
		if (!isset($changeSet['isLive']) && !isset($changeSet['lifecycleState'])) {
			return;
		}

		$targetType = EntityReferenceTypeAliases::normalize($state->getObjectType());
		$targetId = (string) $state->getObjectId();
		$siteId = $state->getSiteId();
		$key = $targetType.':'.$targetId;

		if ($state->isLive()) {
			$this->pendingRestored[$key] = [
				'targetType' => $targetType,
				'targetId' => $targetId,
				'siteId' => $siteId,
				'allSites' => 0 === $siteId,
			];
		} else {
			$reason = 'archived' === $state->getLifecycleState() ? 'target_archived' : 'target_unpublished';
			$this->pendingBroken[$key] = [
				'targetType' => $targetType,
				'targetId' => $targetId,
				'siteId' => $siteId,
				'reason' => $reason,
				'allSites' => 0 === $siteId,
			];
		}
	}
}
