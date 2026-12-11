<?php

declare(strict_types=1);

namespace iikiti\CMS\Search\Listener;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Events;
use Doctrine\Persistence\ObjectManager;
use iikiti\CMS\Content\Bulk\BulkOperationContext;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\ObjectProperty;
use iikiti\CMS\Search\Service\IndexManager;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Keeps search index tables in sync when {@see DbObject} entities or their
 * non-secret {@see ObjectProperty} records are written or removed.
 *
 * Affected objects (and pre-deletion IDs/discriminator types) are snapshotted
 * during onFlush before Doctrine clears entity identifiers on deletion, then
 * processed in postFlush after database changes have been flushed.
 *
 * Failures are logged but never thrown, so search indexing problems cannot
 * break the primary save/delete operation.
 */
#[AsDoctrineListener(Events::onFlush)]
#[AsDoctrineListener(Events::postFlush)]
#[AsDoctrineListener(Events::onClear)]
class SearchIndexListener implements ResetInterface
{
	/** @var array<int,array{object:DbObject,type:string}> */
	private array $toIndex = [];

	/** @var array<int,array{object:DbObject,id:int|string|null,type:string}> */
	private array $toRemove = [];

	public function __construct(
		private readonly IndexManager $indexManager,
		private readonly LoggerInterface $logger = new NullLogger(),
		private readonly ?BulkOperationContext $bulkContext = null,
	) {
	}

	public function onFlush(OnFlushEventArgs $args): void
	{
		if (!$this->indexManager->isAutoIndex()) {
			return;
		}

		$em = $args->getObjectManager();
		$uow = $em->getUnitOfWork();

		foreach ($uow->getScheduledEntityDeletions() as $entity) {
			if ($entity instanceof DbObject) {
				$oid = spl_object_id($entity);
				$this->toRemove[$oid] = [
					'object' => $entity,
					'id' => $entity->getId(),
					'type' => $this->resolveObjectType($em, $entity),
				];
				unset($this->toIndex[$oid]);
			}
		}

		foreach ($uow->getScheduledEntityInsertions() as $entity) {
			if ($entity instanceof DbObject) {
				$this->scheduleIndex($em, $entity);
			} elseif ($entity instanceof ObjectProperty) {
				$this->schedulePropertyOwner($em, $entity);
			}
		}

		foreach ($uow->getScheduledEntityUpdates() as $entity) {
			if ($entity instanceof DbObject) {
				$this->scheduleIndex($em, $entity);
			} elseif ($entity instanceof ObjectProperty) {
				$this->schedulePropertyOwner($em, $entity);
			}
		}

		foreach ($uow->getScheduledEntityDeletions() as $entity) {
			if ($entity instanceof ObjectProperty) {
				$this->schedulePropertyOwner($em, $entity);
			}
		}
	}

	private function scheduleIndex(ObjectManager $em, DbObject $object): void
	{
		$oid = spl_object_id($object);
		if (!isset($this->toRemove[$oid])) {
			$this->toIndex[$oid] = [
				'object' => $object,
				'type' => $this->resolveObjectType($em, $object),
			];
		}
	}

	private function schedulePropertyOwner(ObjectManager $em, ObjectProperty $property): void
	{
		if ($property->isSecret()) {
			return;
		}

		$owner = $property->getObject();
		if ($owner instanceof DbObject) {
			$this->scheduleIndex($em, $owner);
		}
	}

	public function postFlush(PostFlushEventArgs $args): void
	{
		if (null !== $this->bulkContext && $this->bulkContext->isActive()) {
			$this->bulkContext->deferSearchChanges($this->toIndex, $this->toRemove);
			$this->reset();

			return;
		}
		$this->processPending();
	}

	public function onClear(): void
	{
		$this->reset();
	}

	public function reset(): void
	{
		$this->toIndex = [];
		$this->toRemove = [];
	}

	private function resolveObjectType(ObjectManager $em, DbObject $object): string
	{
		$explicit = $object->getType();
		if (null !== $explicit && '' !== trim($explicit)) {
			return strtolower(trim($explicit));
		}

		if ($em instanceof EntityManagerInterface) {
			try {
				$metadata = $em->getClassMetadata($object::class);
				if (is_string($metadata->discriminatorValue) && '' !== trim($metadata->discriminatorValue)) {
					return strtolower(trim($metadata->discriminatorValue));
				}
			} catch (\Throwable) {
			}
		}

		return strtolower(new \ReflectionClass($object)->getShortName());
	}

	private function processPending(): void
	{
		$toIndex = $this->toIndex;
		$toRemove = $this->toRemove;
		$this->toIndex = [];
		$this->toRemove = [];

		foreach ($toIndex as $entry) {
			$object = $entry['object'];
			try {
				$this->indexManager->reindexObject($object, $entry['type']);
			} catch (\Throwable $e) {
				$this->logger->error('Search index update failed: '.$e->getMessage(), [
					'object_id' => $object->getId(),
					'object_type' => $entry['type'],
				]);
			}
		}

		foreach ($toRemove as $entry) {
			$object = $entry['object'];
			try {
				$this->indexManager->removeFromIndexes($object, $entry['type'], $entry['id']);
			} catch (\Throwable $e) {
				$this->logger->error('Search index removal failed: '.$e->getMessage(), [
					'object_id' => $entry['id'],
					'object_type' => $entry['type'],
				]);
			}
		}
	}
}
