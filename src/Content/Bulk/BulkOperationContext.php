<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Bulk;

use iikiti\CMS\Cache\Edge\CacheTagInvalidator;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Search\Service\IndexManager;
use iikiti\CMS\Service\DatabaseCacheManager;
use iikiti\CMS\Web\BlockEditor\Render\RenderedFragmentCache;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Request-scoped buffer that defers cache invalidations, search-index writes,
 * and post-commit callbacks (e.g. Messenger dispatches) until an enclosing
 * bulk transaction commits. Single-item flows are untouched when depth === 0.
 */
final class BulkOperationContext implements ResetInterface
{
	private int $depth = 0;

	/** @var array<string,true> */
	private array $affectedClasses = [];

	private bool $renderedFragmentsAffected = false;

	/** @var array<int,list<string>> */
	private array $tagsBySite = [];

	private bool $fallbackGlobal = false;

	/** @var array<int,array{object:DbObject,type:string}> */
	private array $searchToIndex = [];

	/** @var array<int,array{object:DbObject,id:int|string|null,type:string}> */
	private array $searchToRemove = [];

	/** @var list<callable():void> */
	private array $postCommitCallbacks = [];

	/** @var list<callable():void> */
	private array $onRollbackCallbacks = [];

	public function __construct(
		private readonly LoggerInterface $logger = new NullLogger(),
	) {
	}

	public function isActive(): bool
	{
		return $this->depth > 0;
	}

	public function begin(): void
	{
		++$this->depth;
	}

	/**
	 * @param array<int,string>       $affectedClasses
	 * @param array<int,list<string>> $tagsBySite
	 */
	public function deferCacheInvalidation(
		array $affectedClasses,
		bool $renderedFragmentsAffected,
		array $tagsBySite,
		bool $fallbackGlobal,
	): void {
		foreach ($affectedClasses as $class) {
			if ('' !== $class) {
				$this->affectedClasses[$class] = true;
			}
		}
		$this->renderedFragmentsAffected = $this->renderedFragmentsAffected || $renderedFragmentsAffected;
		foreach ($tagsBySite as $siteId => $tags) {
			$this->tagsBySite[$siteId] = array_values(array_unique(array_merge($this->tagsBySite[$siteId] ?? [], $tags)));
		}
		$this->fallbackGlobal = $this->fallbackGlobal || $fallbackGlobal;
	}

	/**
	 * @param array<int,array{object:DbObject,type:string}>                    $toIndex
	 * @param array<int,array{object:DbObject,id:int|string|null,type:string}> $toRemove
	 */
	public function deferSearchChanges(array $toIndex, array $toRemove): void
	{
		foreach ($toRemove as $oid => $entry) {
			$this->searchToRemove[$oid] = $entry;
			unset($this->searchToIndex[$oid]);
		}
		foreach ($toIndex as $oid => $entry) {
			if (!isset($this->searchToRemove[$oid])) {
				$this->searchToIndex[$oid] = $entry;
			}
		}
	}

	/**
	 * @param callable():void $callback
	 */
	public function deferPostCommit(callable $callback): void
	{
		if (!$this->isActive()) {
			$callback();

			return;
		}
		$this->postCommitCallbacks[] = $callback;
	}

	/**
	 * @param callable():void $callback
	 */
	public function deferRollback(callable $callback): void
	{
		if (!$this->isActive()) {
			return;
		}
		$this->onRollbackCallbacks[] = $callback;
	}

	public function commit(
		?DatabaseCacheManager $cacheManager = null,
		?RenderedFragmentCache $renderedFragmentCache = null,
		?CacheTagInvalidator $tagInvalidator = null,
		?IndexManager $indexManager = null,
	): void {
		if ($this->depth > 0) {
			--$this->depth;
		}
		if ($this->depth > 0) {
			return;
		}

		$classes = array_keys($this->affectedClasses);
		$renderedFragments = $this->renderedFragmentsAffected;
		$tagsBySite = $this->tagsBySite;
		$fallbackGlobal = $this->fallbackGlobal;
		$toIndex = $this->searchToIndex;
		$toRemove = $this->searchToRemove;
		$callbacks = $this->postCommitCallbacks;
		$this->clearBuffers();

		if (null !== $cacheManager) {
			foreach ($classes as $entityClass) {
				$cacheManager->invalidate($entityClass);
			}
		}
		if (null !== $tagInvalidator) {
			if ($fallbackGlobal) {
				$allTags = [];
				foreach ($tagsBySite as $tags) {
					$allTags = array_merge($allTags, $tags);
				}
				$tagInvalidator->invalidate(0, array_values(array_unique($allTags)), fallbackGlobal: true);
			} elseif ([] !== $tagsBySite) {
				foreach ($tagsBySite as $siteId => $tags) {
					$tagInvalidator->invalidate($siteId, $tags, fallbackGlobal: false);
				}
			}
		} elseif ($renderedFragments) {
			$renderedFragmentCache?->invalidateCmsDependencies();
		}

		if (null !== $indexManager) {
			foreach ($toRemove as $entry) {
				if (null === $entry['id']) {
					continue;
				}
				try {
					$indexManager->removeFromIndexes($entry['object'], $entry['type'], $entry['id']);
				} catch (\Throwable $e) {
					$this->logger->error('Bulk post-commit search removal failed.', [
						'objectId' => $entry['id'],
						'error' => $e->getMessage(),
					]);
				}
			}
			foreach ($toIndex as $entry) {
				if (null === $entry['object']->getId()) {
					continue;
				}
				try {
					$indexManager->reindexObject($entry['object'], $entry['type']);
				} catch (\Throwable $e) {
					$this->logger->error('Bulk post-commit search indexing failed.', [
						'objectId' => $entry['object']->getId(),
						'error' => $e->getMessage(),
					]);
				}
			}
		}

		foreach ($callbacks as $callback) {
			try {
				$callback();
			} catch (\Throwable $e) {
				$this->logger->error('Bulk post-commit callback failed.', [
					'error' => $e->getMessage(),
				]);
			}
		}
	}

	public function rollback(?DatabaseCacheManager $cacheManager = null): void
	{
		if ($this->depth > 0) {
			--$this->depth;
		}
		$hadDirty = [] !== $this->affectedClasses || $this->renderedFragmentsAffected;
		$rollbackCallbacks = $this->onRollbackCallbacks;
		$this->clearBuffers();
		foreach ($rollbackCallbacks as $callback) {
			try {
				$callback();
			} catch (\Throwable $e) {
				$this->logger->error('Bulk rollback cleanup callback failed.', [
					'error' => $e->getMessage(),
				]);
			}
		}
		if ($hadDirty && null !== $cacheManager) {
			// Idempotent generation bump ensures no stale cache entry survives a rolled-back batch.
			$cacheManager->invalidate(DbObject::class);
		}
	}

	public function reset(): void
	{
		$this->depth = 0;
		$this->clearBuffers();
	}

	private function clearBuffers(): void
	{
		$this->affectedClasses = [];
		$this->renderedFragmentsAffected = false;
		$this->tagsBySite = [];
		$this->fallbackGlobal = false;
		$this->searchToIndex = [];
		$this->searchToRemove = [];
		$this->postCommitCallbacks = [];
		$this->onRollbackCallbacks = [];
	}
}
