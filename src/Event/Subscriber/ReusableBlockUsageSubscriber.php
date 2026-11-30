<?php

declare(strict_types=1);

namespace iikiti\CMS\Event\Subscriber;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Events;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\ObjectProperty;
use iikiti\CMS\Web\BlockEditor\Reusable\ReusableBlockUsageIndexer;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Keeps `reusable_block_usages` synchronized whenever templates, pages, shells,
 * or reusable blocks (or their block-tree properties) are persisted, updated,
 * or deleted.
 */
#[AsDoctrineListener(Events::onFlush)]
#[AsDoctrineListener(Events::postFlush)]
#[AsDoctrineListener(Events::onClear)]
final class ReusableBlockUsageSubscriber implements ResetInterface
{
	/** @var array<int, DbObject> */
	private array $pendingReindexEntities = [];

	/** @var array<string, array{0: string, 1: int|string}> */
	private array $pendingDeletes = [];

	private bool $processing = false;

	public function __construct(
		private readonly ReusableBlockUsageIndexer $indexer,
	) {
	}

	public function onClear(): void
	{
		$this->reset();
	}

	public function reset(): void
	{
		$this->pendingReindexEntities = [];
		$this->pendingDeletes = [];
		$this->processing = false;
	}

	public function onFlush(OnFlushEventArgs $args): void
	{
		if ($this->processing) {
			return;
		}

		$this->pendingReindexEntities = [];
		$this->pendingDeletes = [];

		$uow = $args->getObjectManager()->getUnitOfWork();

		foreach ($uow->getScheduledEntityInsertions() as $entity) {
			if ($entity instanceof DbObject && null !== ReusableBlockUsageIndexer::contextTypeForObject($entity)) {
				$this->pendingReindexEntities[spl_object_id($entity)] = $entity;
			} elseif ($entity instanceof ObjectProperty && $this->isTrackedProperty($entity)) {
				$this->queueOwner($entity->getObject());
			}
		}

		foreach ($uow->getScheduledEntityUpdates() as $entity) {
			if ($entity instanceof DbObject && null !== ReusableBlockUsageIndexer::contextTypeForObject($entity)) {
				$this->pendingReindexEntities[spl_object_id($entity)] = $entity;
			} elseif ($entity instanceof ObjectProperty && $this->isTrackedProperty($entity)) {
				$this->queueOwner($entity->getObject());
			}
		}

		foreach ($uow->getScheduledEntityDeletions() as $entity) {
			if ($entity instanceof DbObject) {
				$contextType = ReusableBlockUsageIndexer::contextTypeForObject($entity);
				$id = $entity->getId();
				if (null !== $contextType && null !== $id) {
					$this->pendingDeletes[$contextType.':'.$id] = [$contextType, $id];
					unset($this->pendingReindexEntities[spl_object_id($entity)]);
				}
			} elseif ($entity instanceof ObjectProperty && $this->isTrackedProperty($entity)) {
				$this->queueOwner($entity->getObject());
			}
		}
	}

	public function postFlush(PostFlushEventArgs $args): void
	{
		if ($this->processing || ([] === $this->pendingReindexEntities && [] === $this->pendingDeletes)) {
			return;
		}

		$entities = $this->pendingReindexEntities;
		$deletes = $this->pendingDeletes;
		$this->pendingReindexEntities = [];
		$this->pendingDeletes = [];

		$this->processing = true;
		try {
			foreach ($deletes as [$contextType, $contextId]) {
				$this->indexer->deleteContext($contextType, $contextId);
			}

			$seen = [];
			foreach ($entities as $entity) {
				$id = $entity->getId();
				$contextType = ReusableBlockUsageIndexer::contextTypeForObject($entity);
				if (null === $id || null === $contextType) {
					continue;
				}
				$key = $contextType.':'.$id;
				if (isset($seen[$key]) || isset($deletes[$key])) {
					continue;
				}
				$seen[$key] = true;
				$this->indexer->reindexContext($contextType, $id);
			}
		} finally {
			$this->processing = false;
		}
	}

	private function queueOwner(?DbObject $owner): void
	{
		if ($owner instanceof DbObject && null !== ReusableBlockUsageIndexer::contextTypeForObject($owner)) {
			$this->pendingReindexEntities[spl_object_id($owner)] = $owner;
		}
	}

	private function isTrackedProperty(ObjectProperty $property): bool
	{
		$name = $property->getName();

		return null !== $name && in_array($name, ReusableBlockUsageIndexer::TRACKED_PROPERTY_NAMES, true);
	}
}
