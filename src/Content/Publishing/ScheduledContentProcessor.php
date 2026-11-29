<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Publishing;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Doctrine\SitePartitionManager;
use iikiti\CMS\Entity\Content\ContentPublishingState;
use iikiti\CMS\Entity\Workflow\WorkflowInstance;
use iikiti\CMS\Search\Service\IndexManager;
use iikiti\CMS\Service\DatabaseCacheManager;
use iikiti\CMS\Web\BlockEditor\Render\RenderedFragmentCache;
use iikiti\CMS\Workflow\Runtime\WorkflowInstanceManager;
use Psr\Log\LoggerInterface;
use Symfony\Component\Notifier\AdminRecipientsProviderInterface;
use Symfony\Component\Notifier\Notification\Notification;
use Symfony\Component\Notifier\NotifierInterface;

/**
 * Processes due scheduled publishes (`publish_at <= now`) and unpublishes
 * (`unpublish_at <= now`) with `FOR UPDATE SKIP LOCKED` concurrency safety
 * and bounded exponential retry backoff.
 */
final readonly class ScheduledContentProcessor
{
	private const MAX_ATTEMPTS = 5;
	private const BACKOFF_MINUTES = [1, 5, 15, 60];

	public function __construct(
		private EntityManagerInterface $entityManager,
		private DatabaseTableNameResolver $tableNames,
		private SitePartitionManager $partitions,
		private ContentWorkflowSubjectResolver $subjectResolver,
		private ContentPublishingStateSynchronizer $synchronizer,
		private WorkflowInstanceManager $workflowInstances,
		private ?RenderedFragmentCache $fragmentCache = null,
		private ?DatabaseCacheManager $dbCache = null,
		private ?IndexManager $searchIndex = null,
		private ?AuditRecorder $auditRecorder = null,
		private ?NotifierInterface $notifier = null,
		private ?AdminRecipientsProviderInterface $adminRecipients = null,
		private ?LoggerInterface $logger = null,
	) {
	}

	/** @return array{published:int, unpublished:int, failed:int} */
	public function processDue(?\DateTimeImmutable $now = null, int $limit = 50, bool $dryRun = false): array
	{
		$clock = ($now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone('UTC'));
		$boundedLimit = max(1, min(500, $limit));
		$connection = $this->entityManager->getConnection();
		$table = $this->tableNames->resolve('content_publishing_states');

		$duePublishes = $connection->fetchAllAssociative(
			sprintf(
				'SELECT object_id, object_type FROM %s WHERE publish_at IS NOT NULL AND publish_at <= :now AND schedule_attempts < :maxAttempts AND (schedule_next_retry_at IS NULL OR schedule_next_retry_at <= :now) ORDER BY publish_at ASC LIMIT :limit',
				$table,
			),
			['now' => $clock->format('Y-m-d H:i:sP'), 'maxAttempts' => self::MAX_ATTEMPTS, 'limit' => $boundedLimit],
			['limit' => \Doctrine\DBAL\ParameterType::INTEGER],
		);

		$dueUnpublishes = $connection->fetchAllAssociative(
			sprintf(
				'SELECT object_id, object_type FROM %s WHERE is_live = true AND unpublish_at IS NOT NULL AND unpublish_at <= :now AND schedule_attempts < :maxAttempts AND (schedule_next_retry_at IS NULL OR schedule_next_retry_at <= :now) ORDER BY unpublish_at ASC LIMIT :limit',
				$table,
			),
			['now' => $clock->format('Y-m-d H:i:sP'), 'maxAttempts' => self::MAX_ATTEMPTS, 'limit' => $boundedLimit],
			['limit' => \Doctrine\DBAL\ParameterType::INTEGER],
		);

		if ($dryRun) {
			return [
				'published' => count($duePublishes),
				'unpublished' => count($dueUnpublishes),
				'failed' => 0,
			];
		}

		$published = 0;
		$unpublished = 0;
		$failed = 0;

		foreach ($duePublishes as $row) {
			if ($this->processOne((int) $row['object_id'], (string) $row['object_type'], 'publish', $clock)) {
				++$published;
			} else {
				++$failed;
			}
		}

		foreach ($dueUnpublishes as $row) {
			if ($this->processOne((int) $row['object_id'], (string) $row['object_type'], 'unpublish', $clock)) {
				++$unpublished;
			} else {
				++$failed;
			}
		}

		return [
			'published' => $published,
			'unpublished' => $unpublished,
			'failed' => $failed,
		];
	}

	private function processOne(int $objectId, string $objectType, string $kind, \DateTimeImmutable $now): bool
	{
		$subject = $this->subjectResolver->resolve($objectType.':'.$objectId);
		if (!$subject instanceof ContentWorkflowSubject) {
			return false;
		}

		if (null !== $subject->revisionTarget) {
			$this->partitions->ensurePartition('content_revisions', $subject->object->getSiteId(), $now);
		}

		$connection = $this->entityManager->getConnection();
		$table = $this->tableNames->resolve('content_publishing_states');

		try {
			$connection->beginTransaction();
			$locked = $connection->fetchAssociative(
				sprintf('SELECT object_id FROM %s WHERE object_id = :id FOR UPDATE SKIP LOCKED', $table),
				['id' => $objectId],
			);
			if (false === $locked) {
				$connection->rollBack();

				return true; // Already locked by another worker.
			}

			$state = $this->entityManager->find(ContentPublishingState::class, $objectId);
			if (!$state instanceof ContentPublishingState) {
				$connection->rollBack();

				return false;
			}

			if ('publish' === $kind) {
				if (null === $state->getPublishAt() || $state->getPublishAt() > $now) {
					$connection->commit();

					return true;
				}
				$instance = $state->getActiveWorkflowInstance();
				if (!$instance instanceof WorkflowInstance) {
					throw new \RuntimeException('Scheduled publish has no active workflow instance.');
				}
				$connection->commit();
				$this->workflowInstances->applyTransition($instance, 'publish_scheduled', null);

				return true;
			}

			// Unpublish path.
			if (!$state->isLive() || null === $state->getUnpublishAt() || $state->getUnpublishAt() > $now) {
				$connection->commit();

				return true;
			}

			$instance = $state->getActiveWorkflowInstance();
			if ($instance instanceof WorkflowInstance && in_array('unpublish_scheduled', $this->workflowInstances->getEnabledTransitionMetadata($instance, null, $subject) ? array_column($this->workflowInstances->getEnabledTransitionMetadata($instance, null, $subject), 'name') : [], true)) {
				$connection->commit();
				$this->workflowInstances->applyTransition($instance, 'unpublish_scheduled', null);

				return true;
			}

			// Live unpublish while a new draft/review/scheduled cycle is in-flight:
			// take live state offline atomically without disrupting the active draft workflow.
			$state->setIsLive(false);
			$state->setUnpublishedAt($now);
			$state->setUnpublishAt(null);
			$state->clearScheduleErrors();
			$this->synchronizer->syncProjection($subject, $state);
			$this->entityManager->flush();
			$connection->commit();

			$this->fragmentCache?->invalidateCmsDependencies();
			$this->dbCache?->invalidate($subject->object::class);
			$this->searchIndex?->removeFromIndexes($subject->object, $subject->objectType, $subject->objectId);
			$this->auditRecorder?->record(
				summary: sprintf('Scheduled-unpublished %s #%d', $subject->objectType, $subject->objectId),
				action: 'unpublished',
				objectType: $subject->typeDefinition->permissionObjectType,
				objectId: $subject->objectId,
				details: ['objectType' => $subject->objectType, 'inFlightDraftPreserved' => true],
			);

			return true;
		} catch (\Throwable $exception) {
			if ($connection->isTransactionActive()) {
				$connection->rollBack();
			}
			$this->recordFailure($objectId, $exception, $now);

			return false;
		}
	}

	private function recordFailure(int $objectId, \Throwable $exception, \DateTimeImmutable $now): void
	{
		$this->logger?->error('Scheduled content transition failed.', ['objectId' => $objectId, 'exception' => $exception]);
		$state = $this->entityManager->find(ContentPublishingState::class, $objectId);
		if (!$state instanceof ContentPublishingState) {
			return;
		}
		$attempt = $state->getScheduleAttempts();
		$backoffMinutes = self::BACKOFF_MINUTES[max(0, min($attempt, count(self::BACKOFF_MINUTES) - 1))];
		$nextRetry = ($attempt + 1) >= self::MAX_ATTEMPTS ? null : $now->modify(sprintf('+%d minutes', $backoffMinutes));
		$state->recordScheduleFailure($exception->getMessage(), $nextRetry);
		$this->entityManager->flush();

		if (($attempt + 1) >= self::MAX_ATTEMPTS && null !== $this->notifier) {
			$recipients = $this->adminRecipients?->getAdminRecipients() ?? [];
			if ([] !== $recipients) {
				try {
					$notification = (new Notification(sprintf('Scheduled publishing halted for %s #%d', $state->getObjectType(), $objectId), ['email']))
						->content($exception->getMessage())
						->importance(Notification::IMPORTANCE_HIGH);
					$this->notifier->send($notification, ...$recipients);
				} catch (\Throwable) {
				}
			}
		}
	}
}
