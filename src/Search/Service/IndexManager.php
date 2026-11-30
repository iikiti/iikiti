<?php

declare(strict_types=1);

namespace iikiti\CMS\Search\Service;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Search\Entity\SearchIndex;
use iikiti\CMS\Search\Event\IndexLifecycleEvent;
use iikiti\CMS\Search\Event\SearchEvents;
use iikiti\CMS\Search\Exception\IndexNotFoundException;
use iikiti\CMS\Search\Repository\SearchIndexRepository;
use iikiti\CMS\Search\Strategy\SearchEngineRegistry;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Manages search index lifecycle: creation, drop, rebuild and sync.
 *
 * This service acts as the orchestration layer between SearchIndex
 * configurations and the concrete {@see \iikiti\CMS\Search\Strategy\SearchEngineInterface}
 * implementations. It resolves the correct engine for each config and delegates
 * the actual DDL/data operations.
 */
final class IndexManager
{
	/** @var array<string,bool> */
	private array $engineExtensionsApplied = [];

	public function __construct(
		private readonly SearchEngineRegistry $engineRegistry,
		private readonly SearchIndexRepository $indexRepository,
		#[Autowire('%iikiti_search.auto_index%')]
		private readonly bool $autoIndex = true,
		private readonly ?EventDispatcherInterface $eventDispatcher = null,
		private readonly ?EntityManagerInterface $entityManager = null,
	) {
	}

	/**
	 * Create the search index table for a configuration.
	 */
	public function createIndex(int|string $indexId): void
	{
		$index = $this->indexRepository->find($indexId);
		if (null === $index) {
			throw IndexNotFoundException::fromId($indexId);
		}

		$engine = $this->engineRegistry->resolveForConfig($index);
		$this->ensureExtensions($engine->getName());
		$engine->createIndex($index);
		$this->eventDispatcher?->dispatch(new IndexLifecycleEvent($index), SearchEvents::INDEX_CREATED);
	}

	/**
	 * Drop the search index table for a configuration.
	 */
	public function dropIndex(int|string $indexId): void
	{
		$index = $this->indexRepository->find($indexId);
		if (null === $index) {
			throw IndexNotFoundException::fromId($indexId);
		}

		$engine = $this->engineRegistry->resolveForConfig($index);
		$engine->dropIndex($index);
		$this->eventDispatcher?->dispatch(new IndexLifecycleEvent($index), SearchEvents::INDEX_DROPPED);
	}

	/**
	 * Rebuild the index from source data.
	 */
	public function rebuildIndex(int|string $indexId): void
	{
		$index = $this->indexRepository->find($indexId);
		if (null === $index) {
			throw IndexNotFoundException::fromId($indexId);
		}

		if (!$index->isEnabled()) {
			return;
		}

		$engine = $this->engineRegistry->resolveForConfig($index);
		$this->ensureExtensions($engine->getName());
		$engine->rebuildIndex($index);
		$this->eventDispatcher?->dispatch(new IndexLifecycleEvent($index), SearchEvents::INDEX_REBUILT);
	}

	/**
	 * Rebuild all enabled indexes.
	 *
	 * @param list<int|string>|null $siteIds
	 */
	public function rebuildAll(?array $siteIds = null): int
	{
		$indexes = $this->findEnabledIndexes($siteIds);
		$count = 0;

		foreach ($indexes as $index) {
			$engine = $this->engineRegistry->resolveForConfig($index);
			$this->ensureExtensions($engine->getName());
			$engine->rebuildIndex($index);
			$this->eventDispatcher?->dispatch(new IndexLifecycleEvent($index), SearchEvents::INDEX_REBUILT);
			++$count;
		}

		return $count;
	}

	/**
	 * Synchronize: ensure all enabled indexes have their tables created.
	 */
	public function syncIndexes(): int
	{
		$indexes = $this->indexRepository->findBy(['isEnabled' => true]);
		$count = 0;

		foreach ($indexes as $index) {
			$engine = $this->engineRegistry->resolveForConfig($index);
			$this->ensureExtensions($engine->getName());
			$engine->createIndex($index);
			$this->eventDispatcher?->dispatch(new IndexLifecycleEvent($index), SearchEvents::INDEX_CREATED);
			++$count;
		}

		return $count;
	}

	/**
	 * Reindex a single object across all enabled indexes that cover its type.
	 */
	public function reindexObject(DbObject $object, ?string $objectType = null): void
	{
		if (!$this->autoIndex) {
			return;
		}

		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$isUnpublished = false === $object->isPublished() || (null !== $object->getUnpublishAt() && $object->getUnpublishAt() <= $now);

		$resolvedType = $this->resolveObjectType($object, $objectType);
		$resolvedId = $object->getId();
		$indexes = $this->findEnabledIndexes(null);

		foreach ($indexes as $index) {
			$engine = $this->engineRegistry->resolveForConfig($index);
			if ($isUnpublished && \iikiti\CMS\Search\Enum\SearchIndexType::Admin !== $index->getType()) {
				if (null !== $resolvedId && '' !== $resolvedType && method_exists($engine, 'removeFromIndexByIdentity')) {
					$engine->removeFromIndexByIdentity($index, $resolvedType, $resolvedId);
				} else {
					$engine->removeFromIndex($index, $object);
				}
				$this->eventDispatcher?->dispatch(
					new IndexLifecycleEvent($index, $object, $resolvedType, $resolvedId),
					SearchEvents::OBJECT_REMOVED,
				);
				continue;
			}

			$engine->reindexObject($index, $object);
			$this->eventDispatcher?->dispatch(
				new IndexLifecycleEvent($index, $object, $resolvedType, $resolvedId),
				SearchEvents::OBJECT_REINDEXED,
			);
		}
	}

	/**
	 * Remove an object from all enabled indexes (including system-locked indexes).
	 */
	public function removeFromIndexes(DbObject $object, ?string $objectType = null, int|string|null $objectId = null): void
	{
		if (!$this->autoIndex) {
			return;
		}

		$resolvedType = $this->resolveObjectType($object, $objectType);
		$resolvedId = $objectId ?? $object->getId();
		$indexes = $this->findEnabledIndexes(null);

		foreach ($indexes as $index) {
			$engine = $this->engineRegistry->resolveForConfig($index);
			if (null !== $resolvedId && '' !== $resolvedType && method_exists($engine, 'removeFromIndexByIdentity')) {
				$engine->removeFromIndexByIdentity($index, $resolvedType, $resolvedId);
			} elseif (null !== $object->getId()) {
				$engine->removeFromIndex($index, $object);
			}
			$this->eventDispatcher?->dispatch(
				new IndexLifecycleEvent($index, $object, $resolvedType, $resolvedId),
				SearchEvents::OBJECT_REMOVED,
			);
		}
	}

	private function resolveObjectType(DbObject $object, ?string $explicitType = null): string
	{
		if (null !== $explicitType && '' !== trim($explicitType)) {
			return strtolower(trim($explicitType));
		}

		$fromObject = $object->getType();
		if (null !== $fromObject && '' !== trim($fromObject)) {
			return strtolower(trim($fromObject));
		}

		if (null !== $this->entityManager) {
			try {
				$metadata = $this->entityManager->getClassMetadata($object::class);
				if (is_string($metadata->discriminatorValue) && '' !== trim($metadata->discriminatorValue)) {
					return strtolower(trim($metadata->discriminatorValue));
				}
			} catch (\Throwable) {
			}
		}

		return strtolower((new \ReflectionClass($object))->getShortName());
	}

	/**
	 * @param ?list<int|string> $siteIds
	 *
	 * @return list<SearchIndex>
	 */
	private function findEnabledIndexes(?array $siteIds): array
	{
		if (null === $siteIds) {
			/** @var list<SearchIndex> $result */
			$result = $this->indexRepository->findBy(['isEnabled' => true]);

			return $result;
		}

		/** @var list<SearchIndex> $result */
		$result = $this->indexRepository->createQueryBuilder('i')->
			where('i.isEnabled = :enabled')->
			andWhere('i.siteId IS NULL OR i.siteId IN (:siteIds)')->
			setParameter('enabled', true)->
			setParameter('siteIds', $siteIds)->
			getQuery()->
			getResult();

		return $result;
	}

	private function ensureExtensions(string $engineName): void
	{
		if (isset($this->engineExtensionsApplied[$engineName])) {
			return;
		}

		// Extensions like pg_trgm are created lazily by the engine itself
		$this->engineExtensionsApplied[$engineName] = true;
	}

	public function isAutoIndex(): bool
	{
		return $this->autoIndex;
	}
}
