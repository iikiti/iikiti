<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Publishing;

use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Content\Publishing\Event\ContentPublishingEvent;
use iikiti\CMS\Content\Publishing\Event\ContentPublishingEvents;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Doctrine\SitePartitionManager;
use iikiti\CMS\Entity\AbstractDigitalAsset;
use iikiti\CMS\Entity\Content\ContentPublishingState;
use iikiti\CMS\Entity\Workflow\WorkflowInstance;
use iikiti\CMS\Event\DigitalAssetEvent;
use iikiti\CMS\Event\DigitalAssetEvents;
use iikiti\CMS\Exception\DigitalAssetPublishBlockedException;
use iikiti\CMS\Mail\CoreEmailSenderProvider;
use iikiti\CMS\Mail\DeliveryMode;
use iikiti\CMS\Mail\EmailSenderInterface;
use iikiti\CMS\Mail\OutboundEmail;
use iikiti\CMS\Search\Service\IndexManager;
use iikiti\CMS\Service\DatabaseCacheManager;
use iikiti\CMS\Web\BlockEditor\Render\RenderedFragmentCache;
use iikiti\CMS\Workflow\Runtime\WorkflowInstanceManager;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Notifier\AdminRecipientsProviderInterface;
use Symfony\Component\Notifier\Recipient\EmailRecipientInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Processes due scheduled publishes (`publish_at <= now`) and unpublishes
 * (`unpublish_at <= now`) with atomic DBAL lease claiming (`schedule_claimed_until`),
 * 3-state outcome accounting, and DBAL-backed bounded exponential retry backoff.
 */
final readonly class ScheduledContentProcessor
{
	private const MAX_ATTEMPTS = 5;
	private const BACKOFF_MINUTES = [1, 5, 15, 60];
	private const LEASE_SECONDS = 300;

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
		private ?EmailSenderInterface $emailSender = null,
		private ?AdminRecipientsProviderInterface $adminRecipients = null,
		private ?LoggerInterface $logger = null,
		private ?ClockInterface $clock = null,
		private ?EventDispatcherInterface $eventDispatcher = null,
	) {
	}

	/** @return array{published:int, unpublished:int, failed:int} */
	public function processDue(?\DateTimeImmutable $now = null, int $limit = 50, bool $dryRun = false): array
	{
		$clock = $this->resolveClock($now);
		$boundedLimit = max(1, min(500, $limit));
		$connection = $this->entityManager->getConnection();
		$table = $this->tableNames->resolve('content_publishing_states');
		$nowFormatted = $clock->format('Y-m-d H:i:sP');

		$duePublishes = $connection->fetchAllAssociative(
			sprintf(
				'SELECT object_id, object_type FROM %s '.
				'WHERE publish_at IS NOT NULL AND publish_at <= :now '.
				'AND schedule_attempts < :maxAttempts '.
				'AND (schedule_next_retry_at IS NULL OR schedule_next_retry_at <= :now) '.
				'AND (schedule_claimed_until IS NULL OR schedule_claimed_until <= :now) '.
				'ORDER BY publish_at ASC LIMIT :limit',
				$table,
			),
			['now' => $nowFormatted, 'maxAttempts' => self::MAX_ATTEMPTS, 'limit' => $boundedLimit],
			['limit' => ParameterType::INTEGER],
		);

		$dueUnpublishes = $connection->fetchAllAssociative(
			sprintf(
				'SELECT object_id, object_type FROM %s '.
				'WHERE is_live = true AND unpublish_at IS NOT NULL AND unpublish_at <= :now '.
				'AND schedule_attempts < :maxAttempts '.
				'AND (schedule_next_retry_at IS NULL OR schedule_next_retry_at <= :now) '.
				'AND (schedule_claimed_until IS NULL OR schedule_claimed_until <= :now) '.
				'ORDER BY unpublish_at ASC LIMIT :limit',
				$table,
			),
			['now' => $nowFormatted, 'maxAttempts' => self::MAX_ATTEMPTS, 'limit' => $boundedLimit],
			['limit' => ParameterType::INTEGER],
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
			if (!$this->entityManager->isOpen()) {
				$this->logger?->error('Stopping scheduled publish batch because the EntityManager is closed.');
				break;
			}
			$outcome = $this->processOne((int) $row['object_id'], (string) $row['object_type'], 'publish', $clock);
			if ('processed' === $outcome) {
				++$published;
			} elseif ('failed' === $outcome) {
				++$failed;
			}
		}

		foreach ($dueUnpublishes as $row) {
			if (!$this->entityManager->isOpen()) {
				$this->logger?->error('Stopping scheduled unpublish batch because the EntityManager is closed.');
				break;
			}
			$outcome = $this->processOne((int) $row['object_id'], (string) $row['object_type'], 'unpublish', $clock);
			if ('processed' === $outcome) {
				++$unpublished;
			} elseif ('failed' === $outcome) {
				++$failed;
			}
		}

		return [
			'published' => $published,
			'unpublished' => $unpublished,
			'failed' => $failed,
		];
	}

	/**
	 * Immediately process a single due item (used by admin retry-now).
	 */
	public function processSingle(int $objectId, string $objectType, ?\DateTimeImmutable $now = null): bool
	{
		$clock = $this->resolveClock($now);
		$state = $this->entityManager->find(ContentPublishingState::class, $objectId);
		if (!$state instanceof ContentPublishingState) {
			return false;
		}
		$this->entityManager->refresh($state);

		if (null !== $state->getPublishAt() && $state->getPublishAt() <= $clock) {
			return 'processed' === $this->processOne($objectId, $objectType, 'publish', $clock);
		}
		if ($state->isLive() && null !== $state->getUnpublishAt() && $state->getUnpublishAt() <= $clock) {
			return 'processed' === $this->processOne($objectId, $objectType, 'unpublish', $clock);
		}

		return false;
	}

	/** @return 'processed'|'skipped'|'failed' */
	private function processOne(int $objectId, string $objectType, string $kind, \DateTimeImmutable $now): string
	{
		$connection = $this->entityManager->getConnection();
		$table = $this->tableNames->resolve('content_publishing_states');
		$leaseUntil = $now->modify(sprintf('+%d seconds', self::LEASE_SECONDS));

		$claimed = $connection->fetchOne(
			sprintf(
				'UPDATE %s SET schedule_claimed_until = :leaseUntil '.
				'WHERE object_id = :id AND (schedule_claimed_until IS NULL OR schedule_claimed_until <= :now) '.
				'RETURNING object_id',
				$table,
			),
			[
				'id' => $objectId,
				'now' => $now->format('Y-m-d H:i:sP'),
				'leaseUntil' => $leaseUntil->format('Y-m-d H:i:sP'),
			],
		);
		if (false === $claimed || null === $claimed) {
			return 'skipped';
		}

		try {
			$subject = $this->subjectResolver->resolve($objectType.':'.$objectId);
			if (!$subject instanceof ContentWorkflowSubject) {
				$this->recordFailure($objectId, new \RuntimeException(sprintf('Could not resolve publishable target %s:%d.', $objectType, $objectId)), $now);

				return 'failed';
			}

			if (null !== $subject->revisionTarget) {
				$this->partitions->ensurePartition('content_revisions', $subject->object->getSiteId(), $now);
			}

			$state = $this->entityManager->find(ContentPublishingState::class, $objectId);
			if (!$state instanceof ContentPublishingState) {
				return 'skipped';
			}
			$this->entityManager->refresh($state);

			if ('publish' === $kind) {
				if (null === $state->getPublishAt() || $state->getPublishAt() > $now) {
					return 'skipped';
				}
				$instance = $state->getActiveWorkflowInstance();
				if (!$instance instanceof WorkflowInstance) {
					throw new \RuntimeException('Scheduled publish has no active workflow instance.');
				}
				$this->workflowInstances->applyTransition($instance, 'publish_scheduled', null);

				return 'processed';
			}

			// Unpublish path.
			if (!$state->isLive() || null === $state->getUnpublishAt() || $state->getUnpublishAt() > $now) {
				return 'skipped';
			}

			$instance = $state->getActiveWorkflowInstance();
			if ($instance instanceof WorkflowInstance) {
				$transitionMetadata = $this->workflowInstances->getEnabledTransitionMetadata($instance, null, $subject);
				if (in_array('unpublish_scheduled', array_column($transitionMetadata, 'name'), true)) {
					$this->workflowInstances->applyTransition($instance, 'unpublish_scheduled', null);

					return 'processed';
				}
			}

			// Live unpublish while a new draft/review/scheduled cycle is in-flight:
			// take live state offline atomically without disrupting the active draft workflow.
			if (!$subject->typeDefinition->supportsUnpublish) {
				return 'skipped';
			}

			$connection->beginTransaction();
			try {
				$connection->fetchOne(
					sprintf('SELECT id FROM %s WHERE id = :id FOR UPDATE', $this->tableNames->resolve('object_identity')),
					['id' => $subject->objectId],
				);

				$state->setIsLive(false);
				$state->setUnpublishedAt($now);
				$state->setUnpublishAt(null);
				$state->clearScheduleErrors();
				if ($instance instanceof WorkflowInstance) {
					$ctx = $instance->getContext();
					$ctx['unpublish_at'] = null;
					$instance->setContext($ctx);
				}
				if ($subject->object instanceof AbstractDigitalAsset) {
					$subject->object->setVisibility(AbstractDigitalAsset::VISIBILITY_PRIVATE);
				}
				$this->synchronizer->syncProjection($subject, $state);
				$this->entityManager->flush();
				$connection->commit();
			} catch (\Throwable $txException) {
				if ($connection->isTransactionActive()) {
					$connection->rollBack();
				}
				$this->entityManager->clear();

				throw $txException;
			}

			if ($subject->object instanceof AbstractDigitalAsset) {
				$this->eventDispatcher?->dispatch(new DigitalAssetEvent($subject->object), DigitalAssetEvents::UPDATED);
			}
			$this->fragmentCache?->invalidateCmsDependencies();
			$this->dbCache?->invalidate($subject->object::class);
			$this->searchIndex?->removeFromIndexes($subject->object, $subject->objectType, $subject->objectId);
			$slug = method_exists($subject->object, 'getSlug') ? $subject->object->getSlug() : null;
			$title = method_exists($subject->object, 'getTitle') ?
				$subject->object->getTitle() :
				(method_exists($subject->object, 'getName') ? $subject->object->getName() : null);
			$this->eventDispatcher?->dispatch(
				new ContentPublishingEvent(
					objectType: $subject->objectType,
					objectId: $subject->objectId,
					siteId: (int) $subject->object->getSiteId(),
					lifecycleState: $state->getLifecycleState(),
					slug: is_string($slug) ? $slug : null,
					title: is_string($title) ? $title : null,
					revisionNumber: $state->getLastPublishedRevisionNumber(),
					scheduledAt: null,
					actorId: null,
					wasScheduled: true,
				),
				ContentPublishingEvents::UNPUBLISHED,
			);
			$this->auditRecorder?->record(
				summary: sprintf('Scheduled-unpublished %s #%d', $subject->objectType, $subject->objectId),
				action: 'unpublished',
				objectType: $subject->typeDefinition->permissionObjectType,
				objectId: $subject->objectId,
				details: ['objectType' => $subject->objectType, 'inFlightDraftPreserved' => true],
			);

			return 'processed';
		} catch (\Throwable $exception) {
			$this->recordFailure($objectId, $exception, $now);

			return 'failed';
		} finally {
			$this->releaseLease($objectId, $leaseUntil);
		}
	}

	private function releaseLease(int $objectId, \DateTimeImmutable $leaseUntil): void
	{
		try {
			$connection = $this->entityManager->getConnection();
			$table = $this->tableNames->resolve('content_publishing_states');
			$connection->executeStatement(
				sprintf('UPDATE %s SET schedule_claimed_until = NULL WHERE object_id = :id AND schedule_claimed_until = :leaseUntil', $table),
				[
					'id' => $objectId,
					'leaseUntil' => $leaseUntil->format('Y-m-d H:i:sP'),
				],
			);
		} catch (\Throwable $e) {
			$this->logger?->warning('Failed to release scheduled content lease.', ['objectId' => $objectId, 'exception' => $e]);
		}
	}

	private function recordFailure(int $objectId, \Throwable $exception, \DateTimeImmutable $now): void
	{
		$this->logger?->error('Scheduled content transition failed.', ['objectId' => $objectId, 'exception' => $exception]);

		$connection = $this->entityManager->getConnection();
		$table = $this->tableNames->resolve('content_publishing_states');
		$row = $connection->fetchAssociative(
			sprintf('SELECT schedule_attempts, object_type FROM %s WHERE object_id = :id', $table),
			['id' => $objectId],
		);
		if (false === $row) {
			return;
		}

		$attempt = (int) $row['schedule_attempts'];
		$nextAttempts = $attempt + 1;
		$backoffMinutes = self::BACKOFF_MINUTES[max(0, min($attempt, count(self::BACKOFF_MINUTES) - 1))];
		$nextRetry = $nextAttempts >= self::MAX_ATTEMPTS ? null : $now->modify(sprintf('+%d minutes', $backoffMinutes));
		$persistedError = $this->sanitizePersistedError($exception);

		$connection->executeStatement(
			sprintf(
				'UPDATE %s SET schedule_attempts = :attempts, schedule_last_error = :error, '.
				'schedule_next_retry_at = :nextRetry, schedule_claimed_until = NULL, updated_at = :now '.
				'WHERE object_id = :id',
				$table,
			),
			[
				'id' => $objectId,
				'attempts' => $nextAttempts,
				'error' => mb_substr($persistedError, 0, 2000),
				'nextRetry' => $nextRetry?->format('Y-m-d H:i:sP'),
				'now' => $now->format('Y-m-d H:i:sP'),
			],
		);

		if ($nextAttempts >= self::MAX_ATTEMPTS && null !== $this->emailSender) {
			$recipients = $this->adminRecipients?->getAdminRecipients() ?? [];
			$addresses = [];
			foreach ($recipients as $recipient) {
				if (!$recipient instanceof EmailRecipientInterface) {
					continue;
				}
				$email = trim($recipient->getEmail());
				if ('' !== $email) {
					$addresses[] = new Address($email);
				}
			}
			if ([] !== $addresses) {
				try {
					$siteId = isset($row['site_id']) && is_numeric($row['site_id']) ? (int) $row['site_id'] : 0;
					$this->emailSender->send(new OutboundEmail(
						senderKey: CoreEmailSenderProvider::SCHEDULED_CONTENT_ALERT,
						siteId: $siteId,
						recipients: $addresses,
						context: [
							'objectType' => (string) $row['object_type'],
							'objectId' => $objectId,
							'message' => $persistedError,
						],
						deliveryMode: DeliveryMode::Sync,
					));
				} catch (\Throwable) {
				}
			}
		}
	}

	private function sanitizePersistedError(\Throwable $exception): string
	{
		if (
			$exception instanceof DigitalAssetPublishBlockedException ||
			$exception instanceof \LogicException ||
			$exception instanceof HttpExceptionInterface
		) {
			return $exception->getMessage();
		}

		return 'Scheduled publishing failed due to an internal error. Check server logs for details.';
	}

	private function resolveClock(?\DateTimeImmutable $now): \DateTimeImmutable
	{
		return ($now ?? $this->clock?->now() ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone('UTC'));
	}
}
