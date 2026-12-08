<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Release;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Content\Release\Adapter\ReleaseExecutionContext;
use iikiti\CMS\Content\Release\Adapter\ReleaseItemAdapterRegistry;
use iikiti\CMS\Content\Release\Event\ContentReleaseEvent;
use iikiti\CMS\Content\Release\Event\ContentReleaseEvents;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Doctrine\SitePartitionManager;
use iikiti\CMS\Entity\Content\ContentReleaseExecution;
use iikiti\CMS\Entity\Content\ContentReleaseItem;
use iikiti\CMS\Entity\Object\ContentRelease;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Profiler\ProfilerTimer;
use iikiti\CMS\Repository\Content\ContentReleaseItemRepository;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Executes an all-or-nothing atomic publish of all items in a {@see ContentRelease}
 * inside a single PostgreSQL transaction with deterministic `object_identity`
 * row locking, in-transaction TOCTOU conflict re-checking, and post-commit
 * cache/search/event/audit dispatch.
 */
final readonly class ReleasePublisher
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private ContentReleaseItemRepository $items,
		private ReleaseItemAdapterRegistry $adapters,
		private ReleaseConflictDetector $conflictDetector,
		private SitePartitionManager $partitions,
		private DatabaseTableNameResolver $tableNames,
		private ?AuditRecorder $auditRecorder = null,
		private ?EventDispatcherInterface $eventDispatcher = null,
		private ?ProfilerTimer $timer = null,
	) {
	}

	public function publish(ContentRelease $release, Site $site, ?User $actor, bool $isScheduled = false): ContentReleaseExecution
	{
		$run = fn (): ContentReleaseExecution => $this->doPublish($release, $site, $actor, $isScheduled);

		return null !== $this->timer ?
			$this->timer->measure('iikiti.release.publish', $run, 'release') :
			$run();
	}

	private function doPublish(ContentRelease $release, Site $site, ?User $actor, bool $isScheduled): ContentReleaseExecution
	{
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$releaseId = (int) $release->getId();
		$siteId = (int) $site->getId();

		if ((int) $release->getSiteId() !== $siteId) {
			throw new \InvalidArgumentException(sprintf('Release #%d does not belong to site #%d.', $releaseId, $siteId));
		}

		// Ensure quarterly revision partition exists BEFORE opening the transaction.
		$this->partitions->ensurePartition('content_revisions', $siteId, $now);

		$releaseItems = $this->items->findForRelease($releaseId);
		$sortedItems = $this->sortItemsForExecution($releaseItems);

		$connection = $this->entityManager->getConnection();
		$identityTable = $this->tableNames->resolve('object_identity');
		$ctx = new ReleaseExecutionContext($release, $actor, $now, $isScheduled);
		$itemResults = [];

		$execution = new ContentReleaseExecution(
			$releaseId,
			$siteId,
			ContentReleaseExecution::ACTION_PUBLISH,
			null !== $actor?->getId() ? (int) $actor->getId() : null,
			$now,
		);

		$connection->beginTransaction();
		try {
			// Deterministic lock ordering: lock release + all DbObject target IDs in ascending order.
			$lockIds = [$releaseId];
			foreach ($sortedItems as $item) {
				if (null !== $item->getTargetId() && in_array($item->getAdapterKey(), ['publishable_object', 'navigation_menu'], true)) {
					$lockIds[] = $item->getTargetId();
				}
			}
			$lockIds = array_values(array_unique($lockIds));
			sort($lockIds, \SORT_NUMERIC);

			$connection->fetchAllAssociative(
				sprintf('SELECT id FROM %s WHERE id IN (:ids) ORDER BY id ASC FOR UPDATE', $identityTable),
				['ids' => $lockIds],
				['ids' => ArrayParameterType::INTEGER],
			);

			// Refresh release inside transaction after lock acquisition to prevent double-publish races.
			$this->entityManager->refresh($release);
			if (!in_array($release->getReleaseStatus(), [ContentRelease::STATUS_APPROVED, ContentRelease::STATUS_SCHEDULED], true)) {
				throw new ConflictHttpException(sprintf('Release #%d is no longer publishable (current status: %s).', $releaseId, $release->getReleaseStatus()));
			}

			// Re-check conflicts inside the transaction after acquiring locks (eliminates TOCTOU).
			$blocking = $this->conflictDetector->blockingOnly(
				$this->conflictDetector->detectForItems($sortedItems, $site, $actor, checkPublishPermissions: null !== $actor),
			);
			if ([] !== $blocking) {
				throw new ConflictHttpException(sprintf('Release #%d cannot be published due to %d blocking conflict(s): %s', $releaseId, count($blocking), $blocking[0]->message));
			}

			$this->entityManager->persist($execution);

			foreach ($sortedItems as $item) {
				$adapter = $this->adapters->getByKey($item->getAdapterKey());
				if (null === $adapter) {
					throw new \RuntimeException(sprintf('Adapter "%s" is not registered.', $item->getAdapterKey()));
				}

				$rollbackSnapshot = $adapter->applyPublish($site, $item, $ctx);
				$item->setRollbackSnapshot($rollbackSnapshot);
				$item->setIsActive(false);

				$itemResults[] = [
					'itemId' => $item->getId(),
					'adapterKey' => $item->getAdapterKey(),
					'targetType' => $item->getTargetType(),
					'targetId' => $item->getTargetId(),
					'operation' => $item->getOperation(),
					'status' => 'published',
				];
			}

			$release->setReleaseStatus(ContentRelease::STATUS_PUBLISHED);
			$release->setReleasePublishedAt($now);
			$release->setReleaseScheduledAt(null);
			$release->setRollbackAvailable(true);
			$execution->markSucceeded($itemResults, $now);

			$this->entityManager->flush();
			$connection->commit();
		} catch (\Throwable $e) {
			if ($connection->isTransactionActive()) {
				$connection->rollBack();
			}
			$this->recordFailedExecution($releaseId, $siteId, $actor, $now, $e->getMessage(), $itemResults);

			throw $e;
		}

		// Post-commit phase: cache invalidation, search reindexing, domain events, audit.
		foreach ($sortedItems as $item) {
			$adapter = $this->adapters->getByKey($item->getAdapterKey());
			$adapter?->afterCommit($site, $item, 'publish', $ctx);
		}

		$this->auditRecorder?->record(
			summary: sprintf('Published content release #%d "%s" (%d items)', $releaseId, $release->getName(), count($sortedItems)),
			action: 'release_published',
			objectType: 'ContentRelease',
			objectId: $releaseId,
			details: [
				'itemCount' => count($sortedItems),
				'scheduled' => $isScheduled,
				'executionId' => $execution->getId(),
			],
			siteId: $siteId,
			actorType: $isScheduled ? 'system' : 'user',
		);

		$this->eventDispatcher?->dispatch(
			new ContentReleaseEvent(
				releaseId: $releaseId,
				siteId: $siteId,
				releaseName: $release->getName(),
				status: ContentRelease::STATUS_PUBLISHED,
				itemCount: count($sortedItems),
				actorId: null !== $actor?->getId() ? (int) $actor->getId() : null,
				wasScheduled: $isScheduled,
			),
			ContentReleaseEvents::PUBLISHED,
		);

		return $execution;
	}

	/**
	 * @param list<ContentReleaseItem> $items
	 *
	 * @return list<ContentReleaseItem>
	 */
	private function sortItemsForExecution(array $items): array
	{
		usort($items, function (ContentReleaseItem $a, ContentReleaseItem $b): int {
			$prioA = $this->adapters->getByKey($a->getAdapterKey())?->getExecutionPriority() ?? 100;
			$prioB = $this->adapters->getByKey($b->getAdapterKey())?->getExecutionPriority() ?? 100;

			return [$prioA, $a->getSortOrder(), $a->getAdapterKey(), $a->getTargetId() ?? PHP_INT_MAX, $a->getId() ?? 0] <=>
				[$prioB, $b->getSortOrder(), $b->getAdapterKey(), $b->getTargetId() ?? PHP_INT_MAX, $b->getId() ?? 0];
		});

		return $items;
	}

	/** @param list<array<string, mixed>> $itemResults */
	private function recordFailedExecution(int $releaseId, int $siteId, ?User $actor, \DateTimeImmutable $now, string $error, array $itemResults): void
	{
		try {
			if (!$this->entityManager->isOpen()) {
				return;
			}
			$this->entityManager->clear();
			$failed = new ContentReleaseExecution(
				$releaseId,
				$siteId,
				ContentReleaseExecution::ACTION_PUBLISH,
				null !== $actor?->getId() ? (int) $actor->getId() : null,
				$now,
			);
			$failed->markFailed($error, $itemResults, $now);
			$this->entityManager->persist($failed);
			$this->entityManager->flush();
		} catch (\Throwable) {
		}
	}
}
