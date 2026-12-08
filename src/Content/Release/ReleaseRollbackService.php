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
 * Performs grouped atomic rollback of a published {@see ContentRelease} in
 * reverse execution priority order using each item's captured `rollback_snapshot`.
 */
final readonly class ReleaseRollbackService
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private ContentReleaseItemRepository $items,
		private ReleaseItemAdapterRegistry $adapters,
		private SitePartitionManager $partitions,
		private DatabaseTableNameResolver $tableNames,
		private ?AuditRecorder $auditRecorder = null,
		private ?EventDispatcherInterface $eventDispatcher = null,
		private ?ProfilerTimer $timer = null,
	) {
	}

	public function rollback(ContentRelease $release, Site $site, ?User $actor, bool $force = false, string $reason = ''): ContentReleaseExecution
	{
		$run = fn (): ContentReleaseExecution => $this->doRollback($release, $site, $actor, $force, $reason);

		return null !== $this->timer ?
			$this->timer->measure('iikiti.release.rollback', $run, 'release') :
			$run();
	}

	private function doRollback(ContentRelease $release, Site $site, ?User $actor, bool $force, string $reason): ContentReleaseExecution
	{
		$releaseId = (int) $release->getId();
		$siteId = (int) $site->getId();
		if ((int) $release->getSiteId() !== $siteId) {
			throw new \InvalidArgumentException(sprintf('Release #%d does not belong to site #%d.', $releaseId, $siteId));
		}
		if (ContentRelease::STATUS_PUBLISHED !== $release->getReleaseStatus() || !$release->isRollbackAvailable()) {
			throw new ConflictHttpException('This release is not eligible for rollback.');
		}

		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

		$this->partitions->ensurePartition('content_revisions', $siteId, $now);

		$releaseItems = $this->items->findForRelease($releaseId);
		// Reverse execution priority order on rollback.
		usort($releaseItems, function (ContentReleaseItem $a, ContentReleaseItem $b): int {
			$prioA = $this->adapters->getByKey($a->getAdapterKey())?->getExecutionPriority() ?? 100;
			$prioB = $this->adapters->getByKey($b->getAdapterKey())?->getExecutionPriority() ?? 100;

			return [$prioB, $b->getSortOrder(), $b->getId() ?? 0] <=> [$prioA, $a->getSortOrder(), $a->getId() ?? 0];
		});

		if (null !== $actor) {
			foreach ($releaseItems as $item) {
				$adapter = $this->adapters->getByKey($item->getAdapterKey());
				$adapter?->authorizeItem($actor, $site, $item->getTargetType(), $item->getTargetId(), $item->getOperation(), 'publish');
			}
		}

		$connection = $this->entityManager->getConnection();
		$identityTable = $this->tableNames->resolve('object_identity');
		$ctx = new ReleaseExecutionContext($release, $actor, $now, isScheduled: false, force: $force);
		$execution = new ContentReleaseExecution(
			$releaseId,
			$siteId,
			ContentReleaseExecution::ACTION_ROLLBACK,
			null !== $actor?->getId() ? (int) $actor->getId() : null,
			$now,
		);
		$itemResults = [];

		$connection->beginTransaction();
		try {
			$lockIds = [$releaseId];
			foreach ($releaseItems as $item) {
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

			// Re-verify release state & post-release divergence inside the transaction after acquiring locks.
			$this->entityManager->refresh($release);
			if (ContentRelease::STATUS_PUBLISHED !== $release->getReleaseStatus() || !$release->isRollbackAvailable()) {
				throw new ConflictHttpException(sprintf('Release #%d is no longer eligible for rollback.', $releaseId));
			}
			if (!$force) {
				foreach ($releaseItems as $item) {
					$adapter = $this->adapters->getByKey($item->getAdapterKey());
					$div = $adapter?->detectPostReleaseDivergence($site, $item);
					if (null !== $div) {
						throw new ConflictHttpException(sprintf('Cannot roll back release #%d: %s (pass force=true to override).', $releaseId, $div->message));
					}
				}
			}

			$this->entityManager->persist($execution);

			foreach ($releaseItems as $item) {
				$adapter = $this->adapters->getByKey($item->getAdapterKey());
				if (null === $adapter) {
					throw new \RuntimeException(sprintf('Adapter "%s" is not registered.', $item->getAdapterKey()));
				}
				$adapter->applyRollback($site, $item, $ctx);
				$itemResults[] = [
					'itemId' => $item->getId(),
					'adapterKey' => $item->getAdapterKey(),
					'targetType' => $item->getTargetType(),
					'targetId' => $item->getTargetId(),
					'status' => 'rolled_back',
				];
			}

			$release->setReleaseStatus(ContentRelease::STATUS_ROLLED_BACK);
			$release->setReleaseRolledBackAt($now);
			$release->setRollbackAvailable(false);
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

		foreach ($releaseItems as $item) {
			$adapter = $this->adapters->getByKey($item->getAdapterKey());
			$adapter?->afterCommit($site, $item, 'rollback', $ctx);
		}

		$this->auditRecorder?->record(
			summary: sprintf('Rolled back content release #%d "%s" (%d items)', $releaseId, $release->getName(), count($releaseItems)),
			action: 'release_rolled_back',
			objectType: 'ContentRelease',
			objectId: $releaseId,
			details: [
				'itemCount' => count($releaseItems),
				'force' => $force,
				'reason' => mb_substr(trim($reason), 0, 500),
				'executionId' => $execution->getId(),
			],
			siteId: $siteId,
		);

		$this->eventDispatcher?->dispatch(
			new ContentReleaseEvent(
				releaseId: $releaseId,
				siteId: $siteId,
				releaseName: $release->getName(),
				status: ContentRelease::STATUS_ROLLED_BACK,
				itemCount: count($releaseItems),
				actorId: null !== $actor?->getId() ? (int) $actor->getId() : null,
			),
			ContentReleaseEvents::ROLLED_BACK,
		);

		return $execution;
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
				ContentReleaseExecution::ACTION_ROLLBACK,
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
