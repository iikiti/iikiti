<?php

declare(strict_types=1);

namespace iikiti\CMS\Event\Subscriber;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Events;
use iikiti\CMS\Cache\Edge\CacheTagInvalidationResolver;
use iikiti\CMS\Cache\Edge\CacheTagInvalidator;
use iikiti\CMS\Content\Bulk\BulkOperationContext;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\DigitalAssetVariant;
use iikiti\CMS\Entity\ObjectProperty;
use iikiti\CMS\Service\DatabaseCacheManager;
use iikiti\CMS\Web\BlockEditor\Render\RenderedFragmentCache;

/**
 * Invalidates database query cache entries when entities are written.
 *
 * Entity class names scheduled for insertion, update or deletion are collected
 * in onFlush and applied in postFlush, after the database write has completed.
 * This bumps the per-entity-class generation so previously cached query
 * results become unreachable.
 */
#[AsDoctrineListener(Events::onFlush)]
#[AsDoctrineListener(Events::postFlush)]
class CacheInvalidationSubscriber
{
	/** @var array<int,string> */
	private array $affectedClasses = [];
	private bool $renderedFragmentsAffected = false;
	/** @var array<int,list<string>> */
	private array $tagsBySite = [];
	private bool $fallbackGlobal = false;

	public function __construct(
		private readonly DatabaseCacheManager $cacheManager,
		private readonly ?RenderedFragmentCache $renderedFragmentCache = null,
		private readonly ?CacheTagInvalidationResolver $tagResolver = null,
		private readonly ?CacheTagInvalidator $tagInvalidator = null,
		private readonly ?BulkOperationContext $bulkContext = null,
	) {
	}

	public function onFlush(OnFlushEventArgs $args): void
	{
		$em = $args->getObjectManager();
		$uow = $em->getUnitOfWork();

		$inserted = array_values($uow->getScheduledEntityInsertions());
		$updated = array_values($uow->getScheduledEntityUpdates());
		$deleted = array_values($uow->getScheduledEntityDeletions());
		$entities = array_merge($inserted, $updated, $deleted);

		$this->tagsBySite = [];
		$this->fallbackGlobal = false;
		if (null !== $this->tagResolver) {
			$changeSets = [];
			foreach ($updated as $entity) {
				$changeSets[spl_object_id($entity)] = $uow->getEntityChangeSet($entity);
			}
			$resolved = $this->tagResolver->resolve($inserted, $updated, $deleted, $changeSets);
			$this->tagsBySite = $resolved['tagsBySite'];
			$this->fallbackGlobal = $resolved['fallbackGlobal'];
		}
		$classes = $this->extractClasses($entities);
		$this->renderedFragmentsAffected = false;
		foreach ($entities as $entity) {
			if ($entity instanceof DbObject) {
				$classes[] = DbObject::class;
				$this->renderedFragmentsAffected = true;
			} elseif ($entity instanceof ObjectProperty) {
				$classes[] = ObjectProperty::class;
				$this->renderedFragmentsAffected = true;
			} elseif ($entity instanceof DigitalAssetVariant) {
				$classes[] = DigitalAssetVariant::class;
				$this->renderedFragmentsAffected = true;
			}
		}

		$collections = array_merge(
			$uow->getScheduledCollectionUpdates(),
			$uow->getScheduledCollectionDeletions(),
		);
		$collectionOwners = [];
		foreach ($collections as $collection) {
			$owner = $collection->getOwner();
			if (null === $owner) {
				continue;
			}
			$classes[] = $owner::class;
			if ($owner instanceof DbObject) {
				$classes[] = DbObject::class;
				$this->renderedFragmentsAffected = true;
				$collectionOwners[] = $owner;
			}
		}

		if (null !== $this->tagResolver && [] !== $collectionOwners) {
			$ownerResolved = $this->tagResolver->resolve([], $collectionOwners, []);
			foreach ($ownerResolved['tagsBySite'] as $siteId => $tags) {
				$this->tagsBySite[$siteId] = array_values(array_unique(array_merge($this->tagsBySite[$siteId] ?? [], $tags)));
			}
			$this->fallbackGlobal = $this->fallbackGlobal || $ownerResolved['fallbackGlobal'];
		}

		$this->affectedClasses = array_values(array_unique(array_filter($classes, static fn (string $c): bool => '' !== $c)));
	}

	public function postFlush(PostFlushEventArgs $args): void
	{
		if (null !== $this->bulkContext && $this->bulkContext->isActive()) {
			$this->bulkContext->deferCacheInvalidation(
				$this->affectedClasses,
				$this->renderedFragmentsAffected,
				$this->tagsBySite,
				$this->fallbackGlobal,
			);
			$this->affectedClasses = [];
			$this->renderedFragmentsAffected = false;
			$this->tagsBySite = [];
			$this->fallbackGlobal = false;

			return;
		}
		foreach ($this->affectedClasses as $entityClass) {
			$this->cacheManager->invalidate($entityClass);
		}
		if (null !== $this->tagInvalidator) {
			if ($this->fallbackGlobal) {
				$allTags = [];
				foreach ($this->tagsBySite as $tags) {
					$allTags = array_merge($allTags, $tags);
				}
				$this->tagInvalidator->invalidate(0, array_values(array_unique($allTags)), fallbackGlobal: true);
			} elseif ([] !== $this->tagsBySite) {
				foreach ($this->tagsBySite as $siteId => $tags) {
					$this->tagInvalidator->invalidate($siteId, $tags, fallbackGlobal: false);
				}
			}
		} elseif ($this->renderedFragmentsAffected) {
			$this->renderedFragmentCache?->invalidateCmsDependencies();
		}
		$this->affectedClasses = [];
		$this->renderedFragmentsAffected = false;
		$this->tagsBySite = [];
		$this->fallbackGlobal = false;
	}

	/**
	 * @param array<object> $entities
	 *
	 * @return array<int,string>
	 */
	private function extractClasses(array $entities): array
	{
		return array_map(static fn (object $entity): string => $entity::class, $entities);
	}
}
