<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Publishing\Action;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Content\Bulk\BulkOperationContext;
use iikiti\CMS\Content\Publishing\ContentPublishingStateSynchronizer;
use iikiti\CMS\Content\Publishing\ContentWorkflowSubject;
use iikiti\CMS\Content\Publishing\Event\ContentPublishingEvent;
use iikiti\CMS\Content\Publishing\Event\ContentPublishingEvents;
use iikiti\CMS\Content\Revision\RestoreScope;
use iikiti\CMS\Content\Revision\RevisionKind;
use iikiti\CMS\Content\Revision\RevisionRecorder;
use iikiti\CMS\Content\Revision\RevisionState;
use iikiti\CMS\DigitalAsset\Publish\DigitalAssetPublishGuardInterface;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Doctrine\SitePartitionManager;
use iikiti\CMS\Entity\AbstractDigitalAsset;
use iikiti\CMS\Entity\ContentRevision;
use iikiti\CMS\Entity\Workflow\WorkflowInstance;
use iikiti\CMS\Event\DigitalAssetEvent;
use iikiti\CMS\Event\DigitalAssetEvents;
use iikiti\CMS\Repository\ContentRevisionRepository;
use iikiti\CMS\Search\Service\IndexManager;
use iikiti\CMS\Service\DatabaseCacheManager;
use iikiti\CMS\Web\BlockEditor\Collaboration\PresenceStore;
use iikiti\CMS\Web\BlockEditor\Collaboration\RoomChannel;
use iikiti\CMS\Web\BlockEditor\Render\RenderedFragmentCache;
use iikiti\CMS\Workflow\Action\WorkflowActionContext;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Shared transactional handler for all `core.content_publishing.*` workflow actions.
 */
final class ContentPublishingActionHandler
{
	/** @var list<array{event: ContentPublishingEvent, name: string}> */
	private array $pendingPostCommitEvents = [];

	/** @param iterable<DigitalAssetPublishGuardInterface> $digitalAssetPublishGuards */
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly ContentPublishingStateSynchronizer $synchronizer,
		private readonly SitePartitionManager $partitions,
		private readonly DatabaseTableNameResolver $tableNames,
		private readonly ?RevisionRecorder $revisionRecorder = null,
		private readonly ?ContentRevisionRepository $revisions = null,
		private readonly ?PresenceStore $presence = null,
		private readonly ?RenderedFragmentCache $fragmentCache = null,
		private readonly ?DatabaseCacheManager $dbCache = null,
		private readonly ?IndexManager $searchIndex = null,
		private readonly ?AuditRecorder $auditRecorder = null,
		#[AutowireIterator('iikiti.digital_asset_publish_guard')]
		private readonly iterable $digitalAssetPublishGuards = [],
		private readonly ?EventDispatcherInterface $eventDispatcher = null,
		private readonly ?BulkOperationContext $bulkContext = null,
	) {
	}

	public function afterCommit(): void
	{
		$events = $this->pendingPostCommitEvents;
		$this->pendingPostCommitEvents = [];
		foreach ($events as $entry) {
			$this->eventDispatcher?->dispatch($entry['event'], $entry['name']);
		}
	}

	public function clearPendingPostCommit(): void
	{
		$this->pendingPostCommitEvents = [];
	}

	public function prepareBeforeTransaction(WorkflowInstance $instance, ?object $subject): void
	{
		if (!$subject instanceof ContentWorkflowSubject || null === $subject->revisionTarget) {
			return;
		}
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$this->partitions->ensurePartition('content_revisions', $subject->object->getSiteId(), $now);
	}

	public function handle(string $actionKey, WorkflowActionContext $context): void
	{
		$subject = $context->subject;
		if (!$subject instanceof ContentWorkflowSubject) {
			throw new \LogicException('Content publishing actions require a ContentWorkflowSubject.');
		}

		// Lock object_identity row deterministically inside the workflow transaction.
		$this->entityManager->getConnection()->fetchOne(
			sprintf('SELECT id FROM %s WHERE id = :id FOR UPDATE', $this->tableNames->resolve('object_identity')),
			['id' => $subject->objectId],
		);

		$state = $this->synchronizer->getOrCreateState($subject);
		$instance = $context->instance;
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$targetPlace = $context->transition->to[0] ?? $state->getLifecycleState();
		$wfContext = $instance->getContext();

		match ($actionKey) {
			'core.content_publishing.submit_for_review' => $this->onSubmitForReview($subject, $state, $instance, $context, $targetPlace, $now),
			'core.content_publishing.request_changes',
			'core.content_publishing.return_to_draft' => $this->onReturnToDraft($subject, $state, $instance, $targetPlace, $actionKey, $context),
			'core.content_publishing.approve' => $this->onApprove($subject, $state, $instance, $context, $targetPlace, $now),
			'core.content_publishing.schedule' => $this->onSchedule($subject, $state, $instance, $context, $targetPlace, $now),
			'core.content_publishing.cancel_schedule' => $this->onCancelSchedule($subject, $state, $instance, $targetPlace),
			'core.content_publishing.publish',
			'core.content_publishing.publish_scheduled' => $this->onPublish($subject, $state, $instance, $context, $targetPlace, $now, 'core.content_publishing.publish_scheduled' === $actionKey),
			'core.content_publishing.start_new_draft' => $this->onStartNewDraft($subject, $state, $instance, $targetPlace),
			'core.content_publishing.unpublish',
			'core.content_publishing.unpublish_scheduled' => $this->onUnpublish($subject, $state, $instance, $context, $targetPlace, $now, 'core.content_publishing.unpublish_scheduled' === $actionKey),
			'core.content_publishing.archive' => $this->onArchive($subject, $state, $instance, $context, $targetPlace, $now),
			default => $this->onGenericStateChange($subject, $state, $instance, $targetPlace),
		};

		if (isset($wfContext['review_note']) && is_string($wfContext['review_note'])) {
			// Leave review_note in instance context; no extra mutation needed.
		}
	}

	private function onSubmitForReview(
		ContentWorkflowSubject $subject,
		\iikiti\CMS\Entity\Content\ContentPublishingState $state,
		WorkflowInstance $instance,
		WorkflowActionContext $context,
		string $targetPlace,
		\DateTimeImmutable $now,
	): void {
		$revNumber = null;
		$contentHash = null;

		if (null !== $subject->revisionTarget && null !== $this->revisionRecorder && null !== $this->revisions) {
			$draft = $subject->revisionTarget->snapshot($subject->object, RevisionState::Draft);
			$this->revisionRecorder->captureDraft($subject->revisionTarget->type(), $subject->object, $draft, $context->actor, $now, force: true);
			$recorded = $this->revisionRecorder->record(
				$subject->revisionTarget->type(),
				$subject->object,
				RevisionKind::ReviewSubmission,
				RevisionState::Draft,
				$draft,
				$now,
				$context->actor?->getId(),
				$context->actor?->getUsername(),
				is_string($instance->getContext()['note'] ?? null) ? $instance->getContext()['note'] : null,
			);
			if (null === $recorded) {
				$recorded = $this->revisions->findLatestByState($subject->object->getSiteId(), $subject->revisionTarget->type(), $subject->objectId, RevisionState::Draft);
			}
			$revNumber = $recorded?->getRevisionNumber();
			$contentHash = $recorded?->getContentHash();
		}

		$state->setLifecycleState($targetPlace);
		$state->setReviewRevisionNumber($revNumber);
		$state->setPublishAt(null);
		$state->setScheduledRevisionNumber(null);

		$ctx = $instance->getContext();
		$ctx['submitted_by_user_id'] = $context->actor?->getId();
		$ctx['submitted_at'] = $now->format(\DateTimeInterface::ATOM);
		$ctx['review_revision_number'] = $revNumber;
		$ctx['review_content_hash'] = $contentHash;
		$instance->setContext($ctx);

		$this->synchronizer->syncProjection($subject, $state, $instance);
		$this->queuePublishingEvent(ContentPublishingEvents::SUBMITTED_FOR_REVIEW, $subject, $targetPlace, $revNumber, null, $context->actor?->getId(), false);
	}

	private function onReturnToDraft(
		ContentWorkflowSubject $subject,
		\iikiti\CMS\Entity\Content\ContentPublishingState $state,
		WorkflowInstance $instance,
		string $targetPlace,
		string $actionKey,
		WorkflowActionContext $context,
	): void {
		$state->setLifecycleState($targetPlace);
		$state->setPublishAt(null);
		$state->setScheduledRevisionNumber(null);
		$state->clearScheduleErrors();
		$this->synchronizer->syncProjection($subject, $state, $instance);
		if ('core.content_publishing.request_changes' === $actionKey) {
			$this->queuePublishingEvent(ContentPublishingEvents::CHANGES_REQUESTED, $subject, $targetPlace, $state->getReviewRevisionNumber(), null, $context->actor?->getId(), false);
		}
	}

	private function onApprove(
		ContentWorkflowSubject $subject,
		\iikiti\CMS\Entity\Content\ContentPublishingState $state,
		WorkflowInstance $instance,
		WorkflowActionContext $context,
		string $targetPlace,
		\DateTimeImmutable $now,
	): void {
		$state->setLifecycleState($targetPlace);
		$ctx = $instance->getContext();
		$ctx['approved_by_user_id'] = $context->actor?->getId();
		$ctx['approved_at'] = $now->format(\DateTimeInterface::ATOM);
		$instance->setContext($ctx);
		$this->synchronizer->syncProjection($subject, $state, $instance);
		$this->queuePublishingEvent(ContentPublishingEvents::APPROVED, $subject, $targetPlace, $state->getReviewRevisionNumber(), null, $context->actor?->getId(), false);
	}

	private function onSchedule(
		ContentWorkflowSubject $subject,
		\iikiti\CMS\Entity\Content\ContentPublishingState $state,
		WorkflowInstance $instance,
		WorkflowActionContext $context,
		string $targetPlace,
		\DateTimeImmutable $now,
	): void {
		$ctx = $instance->getContext();
		$publishAt = $this->parseDateTime($ctx['publish_at'] ?? null, 'publish_at is required for scheduling.');
		if ($publishAt < $now->modify('-60 seconds')) {
			throw new \InvalidArgumentException('publish_at must be in the future.');
		}

		$unpublishAt = null;
		if (isset($ctx['unpublish_at']) && '' !== $ctx['unpublish_at']) {
			if (!$subject->typeDefinition->supportsUnpublish) {
				throw new \InvalidArgumentException(sprintf('Content type "%s" does not support unpublish_at.', $subject->objectType));
			}
			$unpublishAt = $this->parseDateTime($ctx['unpublish_at'], 'unpublish_at must be a valid ISO-8601 timestamp.');
			if ($unpublishAt <= $publishAt) {
				throw new \InvalidArgumentException('unpublish_at must be strictly after publish_at.');
			}
		}

		$scheduledRev = $state->getScheduledRevisionNumber() ?? $state->getReviewRevisionNumber();
		if (null === $scheduledRev && null !== $subject->revisionTarget && null !== $this->revisionRecorder && null !== $this->revisions) {
			$draft = $subject->revisionTarget->snapshot($subject->object, RevisionState::Draft);
			$this->revisionRecorder->captureDraft($subject->revisionTarget->type(), $subject->object, $draft, $context->actor, $now, force: true);
			$latest = $this->revisions->findLatestByState($subject->object->getSiteId(), $subject->revisionTarget->type(), $subject->objectId, RevisionState::Draft);
			$scheduledRev = $latest?->getRevisionNumber();
		}

		$state->setLifecycleState($targetPlace);
		$state->setPublishAt($publishAt);
		$state->setUnpublishAt($unpublishAt);
		$state->setScheduledRevisionNumber($scheduledRev);
		$state->setScheduledByUserId($context->actor?->getId());
		$state->clearScheduleErrors();

		// Overwrite persistent workflow context keys so cleared unpublish_at cannot resurrect later.
		$ctx['publish_at'] = $publishAt->format(\DateTimeInterface::ATOM);
		$ctx['unpublish_at'] = $unpublishAt?->format(\DateTimeInterface::ATOM);
		$instance->setContext($ctx);

		$this->synchronizer->syncProjection($subject, $state, $instance);
		$this->queuePublishingEvent(ContentPublishingEvents::SCHEDULED, $subject, $targetPlace, $scheduledRev, $publishAt, $context->actor?->getId(), false);
	}

	private function onCancelSchedule(
		ContentWorkflowSubject $subject,
		\iikiti\CMS\Entity\Content\ContentPublishingState $state,
		WorkflowInstance $instance,
		string $targetPlace,
	): void {
		$ctx = $instance->getContext();
		$cancelTarget = is_string($ctx['cancel_target'] ?? null) ? $ctx['cancel_target'] : 'all';

		$state->setLifecycleState($targetPlace);
		$state->setPublishAt(null);
		$state->setScheduledRevisionNumber(null);
		if ('all' === $cancelTarget || !$state->isLive()) {
			$state->setUnpublishAt(null);
			$ctx['unpublish_at'] = null;
		}
		$ctx['publish_at'] = null;
		unset($ctx['cancel_target']);
		$instance->setContext($ctx);

		$state->clearScheduleErrors();
		$this->synchronizer->syncProjection($subject, $state, $instance);
	}

	private function onPublish(
		ContentWorkflowSubject $subject,
		\iikiti\CMS\Entity\Content\ContentPublishingState $state,
		WorkflowInstance $instance,
		WorkflowActionContext $context,
		string $targetPlace,
		\DateTimeImmutable $now,
		bool $isScheduled,
	): void {
		if ($subject->object instanceof AbstractDigitalAsset) {
			foreach ($this->digitalAssetPublishGuards as $guard) {
				$guard->assertCanPublish($subject->object, $context->actor);
			}
		}

		$ctx = $instance->getContext();
		$unpublishAt = $state->getUnpublishAt();
		if (isset($ctx['unpublish_at']) && '' !== $ctx['unpublish_at']) {
			if (!$subject->typeDefinition->supportsUnpublish) {
				throw new \InvalidArgumentException(sprintf('Content type "%s" does not support unpublish_at.', $subject->objectType));
			}
			$parsedUnpublish = $this->parseDateTime($ctx['unpublish_at'], 'unpublish_at must be a valid ISO-8601 timestamp.');
			if ($parsedUnpublish <= $now) {
				throw new \InvalidArgumentException('unpublish_at must be in the future.');
			}
			$unpublishAt = $parsedUnpublish;
		} elseif (null !== $unpublishAt && $unpublishAt <= $now) {
			$unpublishAt = null;
		}

		$publishedRevNumber = $state->getLastPublishedRevisionNumber();
		if (null !== $subject->revisionTarget && null !== $this->revisionRecorder) {
			$pinnedRevNumber = $isScheduled ?
				($state->getScheduledRevisionNumber() ?? $state->getReviewRevisionNumber()) :
				$state->getReviewRevisionNumber();

			if (null !== $pinnedRevNumber && null !== $this->revisions) {
				$pinned = $this->revisions->findOneByNumber($subject->object->getSiteId(), $subject->revisionTarget->type(), $subject->objectId, $pinnedRevNumber);
				if ($pinned instanceof ContentRevision) {
					$subject->revisionTarget->applyToDraft($subject->object, $pinned->getSnapshot(), RestoreScope::Both);
				}
			} else {
				$draft = $subject->revisionTarget->snapshot($subject->object, RevisionState::Draft);
				$this->revisionRecorder->captureDraft($subject->revisionTarget->type(), $subject->object, $draft, $context->actor, $now, force: true);
			}

			$contentLocale = is_string($ctx['content_locale'] ?? null) && '' !== $ctx['content_locale'] ? $ctx['content_locale'] : null;
			if ($subject->revisionTarget instanceof \iikiti\CMS\Content\Revision\Target\ObjectBlocksRevisionTarget) {
				$subject->revisionTarget->publishChannels($subject->object, RestoreScope::Both, $contentLocale);
			} else {
				$subject->revisionTarget->publishChannels($subject->object, RestoreScope::Both);
			}
			$publishedSnapshot = $subject->revisionTarget->snapshot($subject->object, RevisionState::Published);
			$recorded = $this->revisionRecorder->record(
				$subject->revisionTarget->type(),
				$subject->object,
				$isScheduled ? RevisionKind::ScheduledPublish : RevisionKind::Publish,
				RevisionState::Published,
				$publishedSnapshot,
				$now,
				$context->actor?->getId(),
				$context->actor?->getUsername(),
			);
			$publishedRevNumber = $recorded?->getRevisionNumber() ?? $publishedRevNumber;

			$epoch = $this->bumpEpoch($subject->object);
			$this->presence?->setContentReplaced(
				$subject->revisionTarget->type(),
				$subject->objectId,
				$epoch,
				$publishedRevNumber ?? 0,
				$context->actor?->getUsername(),
			);
		}

		$state->setLifecycleState($targetPlace);
		$state->setIsLive(true);
		$state->setPublishedAt($now);
		$state->setLastPublishedRevisionNumber($publishedRevNumber);
		$state->setPublishAt(null);
		$state->setScheduledRevisionNumber(null);
		$state->setReviewRevisionNumber(null);
		$state->setUnpublishAt($unpublishAt);
		$state->clearScheduleErrors();

		$ctx['publish_at'] = null;
		$ctx['unpublish_at'] = $unpublishAt?->format(\DateTimeInterface::ATOM);
		$instance->setContext($ctx);

		if ($subject->object instanceof AbstractDigitalAsset) {
			$subject->object->setVisibility(AbstractDigitalAsset::VISIBILITY_PUBLIC);
		}

		$this->synchronizer->syncProjection($subject, $state, $instance);
		$this->invalidateCaches($subject);
		$this->reindexSubject($subject);
		if ($subject->object instanceof AbstractDigitalAsset) {
			$this->eventDispatcher?->dispatch(new DigitalAssetEvent($subject->object), DigitalAssetEvents::UPDATED);
		}

		$this->auditRecorder?->record(
			summary: sprintf('%s %s #%d', $isScheduled ? 'Scheduled-published' : 'Published', $subject->objectType, $subject->objectId),
			action: 'published',
			objectType: $subject->typeDefinition->permissionObjectType,
			objectId: $subject->objectId,
			details: ['objectType' => $subject->objectType, 'revisionNumber' => $publishedRevNumber],
		);
		$this->queuePublishingEvent(ContentPublishingEvents::PUBLISHED, $subject, $targetPlace, $publishedRevNumber, null, $context->actor?->getId(), $isScheduled);
	}

	private function onStartNewDraft(
		ContentWorkflowSubject $subject,
		\iikiti\CMS\Entity\Content\ContentPublishingState $state,
		WorkflowInstance $instance,
		string $targetPlace,
	): void {
		$state->setLifecycleState($targetPlace);
		$state->setReviewRevisionNumber(null);
		$state->setScheduledRevisionNumber(null);
		$state->setPublishAt(null);
		// Keep is_live = true so the published version stays live while editing the new draft.
		$this->synchronizer->syncProjection($subject, $state, $instance);
	}

	private function onUnpublish(
		ContentWorkflowSubject $subject,
		\iikiti\CMS\Entity\Content\ContentPublishingState $state,
		WorkflowInstance $instance,
		WorkflowActionContext $context,
		string $targetPlace,
		\DateTimeImmutable $now,
		bool $isScheduled = false,
	): void {
		if (!$subject->typeDefinition->supportsUnpublish) {
			throw new UnprocessableEntityHttpException(sprintf('Content type "%s" cannot be unpublished.', $subject->objectType));
		}

		$state->setLifecycleState($targetPlace);
		$state->setIsLive(false);
		$state->setUnpublishedAt($now);
		$state->setPublishAt(null);
		$state->setUnpublishAt(null);
		$state->setScheduledRevisionNumber(null);
		$state->clearScheduleErrors();

		$ctx = $instance->getContext();
		$ctx['publish_at'] = null;
		$ctx['unpublish_at'] = null;
		$instance->setContext($ctx);

		if ($subject->object instanceof AbstractDigitalAsset) {
			$subject->object->setVisibility(AbstractDigitalAsset::VISIBILITY_PRIVATE);
		}

		$this->synchronizer->syncProjection($subject, $state, $instance);
		$this->invalidateCaches($subject);
		$this->removeSubjectFromIndex($subject);
		if ($subject->object instanceof AbstractDigitalAsset) {
			$this->eventDispatcher?->dispatch(new DigitalAssetEvent($subject->object), DigitalAssetEvents::UPDATED);
		}

		$this->auditRecorder?->record(
			summary: sprintf('Unpublished %s #%d', $subject->objectType, $subject->objectId),
			action: 'unpublished',
			objectType: $subject->typeDefinition->permissionObjectType,
			objectId: $subject->objectId,
			details: ['objectType' => $subject->objectType],
		);
		$this->queuePublishingEvent(ContentPublishingEvents::UNPUBLISHED, $subject, $targetPlace, $state->getLastPublishedRevisionNumber(), null, $context->actor?->getId(), $isScheduled);
	}

	private function onArchive(
		ContentWorkflowSubject $subject,
		\iikiti\CMS\Entity\Content\ContentPublishingState $state,
		WorkflowInstance $instance,
		WorkflowActionContext $context,
		string $targetPlace,
		\DateTimeImmutable $now,
	): void {
		if ('site_home' === $subject->objectType) {
			throw new UnprocessableEntityHttpException('Site Home cannot be archived.');
		}

		$state->setLifecycleState($targetPlace);
		if ($subject->typeDefinition->supportsUnpublish) {
			$state->setIsLive(false);
		}
		$state->setArchivedAt($now);
		$state->setPublishAt(null);
		$state->setUnpublishAt(null);
		$state->setScheduledRevisionNumber(null);
		$state->clearScheduleErrors();

		$ctx = $instance->getContext();
		$ctx['publish_at'] = null;
		$ctx['unpublish_at'] = null;
		$instance->setContext($ctx);

		if ($subject->object instanceof AbstractDigitalAsset) {
			$subject->object->setVisibility(AbstractDigitalAsset::VISIBILITY_PRIVATE);
		}

		$this->synchronizer->syncProjection($subject, $state, $instance);
		$this->invalidateCaches($subject);
		if ($subject->typeDefinition->supportsUnpublish) {
			$this->removeSubjectFromIndex($subject);
		}
		if ($subject->object instanceof AbstractDigitalAsset) {
			$this->eventDispatcher?->dispatch(new DigitalAssetEvent($subject->object), DigitalAssetEvents::UPDATED);
		}

		$this->auditRecorder?->record(
			summary: sprintf('Archived %s #%d', $subject->objectType, $subject->objectId),
			action: 'archived',
			objectType: $subject->typeDefinition->permissionObjectType,
			objectId: $subject->objectId,
			details: ['objectType' => $subject->objectType],
		);
		$this->queuePublishingEvent(ContentPublishingEvents::ARCHIVED, $subject, $targetPlace, $state->getLastPublishedRevisionNumber(), null, $context->actor?->getId(), false);
	}

	private function queuePublishingEvent(
		string $eventName,
		ContentWorkflowSubject $subject,
		string $lifecycleState,
		?int $revisionNumber,
		?\DateTimeImmutable $scheduledAt,
		int|string|null $actorId,
		bool $wasScheduled,
	): void {
		$slug = method_exists($subject->object, 'getSlug') ? $subject->object->getSlug() : null;
		$title = method_exists($subject->object, 'getTitle') ?
			$subject->object->getTitle() :
			(method_exists($subject->object, 'getName') ? $subject->object->getName() : null);

		$this->pendingPostCommitEvents[] = [
			'name' => $eventName,
			'event' => new ContentPublishingEvent(
				objectType: $subject->objectType,
				objectId: $subject->objectId,
				siteId: (int) $subject->object->getSiteId(),
				lifecycleState: $lifecycleState,
				slug: is_string($slug) ? $slug : null,
				title: is_string($title) ? $title : null,
				revisionNumber: $revisionNumber,
				scheduledAt: $scheduledAt,
				actorId: null !== $actorId ? (int) $actorId : null,
				wasScheduled: $wasScheduled,
			),
		];
	}

	private function onGenericStateChange(
		ContentWorkflowSubject $subject,
		\iikiti\CMS\Entity\Content\ContentPublishingState $state,
		WorkflowInstance $instance,
		string $targetPlace,
	): void {
		$state->setLifecycleState($targetPlace);
		$this->synchronizer->syncProjection($subject, $state, $instance);
	}

	private function invalidateCaches(ContentWorkflowSubject $subject): void
	{
		if (null !== $this->bulkContext && $this->bulkContext->isActive()) {
			$this->bulkContext->deferCacheInvalidation([$subject->object::class, \iikiti\CMS\Entity\DbObject::class], true, [], false);

			return;
		}
		$this->fragmentCache?->invalidateCmsDependencies();
		$this->dbCache?->invalidate($subject->object::class);
	}

	private function reindexSubject(ContentWorkflowSubject $subject): void
	{
		if (null !== $this->bulkContext && $this->bulkContext->isActive()) {
			$this->bulkContext->deferSearchChanges(
				[spl_object_id($subject->object) => ['object' => $subject->object, 'type' => $subject->objectType]],
				[],
			);

			return;
		}
		$this->searchIndex?->reindexObject($subject->object, $subject->objectType);
	}

	private function removeSubjectFromIndex(ContentWorkflowSubject $subject): void
	{
		if (null !== $this->bulkContext && $this->bulkContext->isActive()) {
			$this->bulkContext->deferSearchChanges(
				[],
				[spl_object_id($subject->object) => ['object' => $subject->object, 'id' => $subject->objectId, 'type' => $subject->objectType]],
			);

			return;
		}
		$this->searchIndex?->removeFromIndexes($subject->object, $subject->objectType, $subject->objectId);
	}

	private function bumpEpoch(\iikiti\CMS\Entity\DbObject $target): int
	{
		$current = $target->getProperties()->get(RoomChannel::EPOCH_PROPERTY)?->getValue();
		$next = (is_numeric($current) ? (int) $current : 0) + 1;
		$target->setProperty(RoomChannel::EPOCH_PROPERTY, $next);

		return $next;
	}

	private function parseDateTime(mixed $value, string $errorMessage): \DateTimeImmutable
	{
		if (!is_string($value) || '' === trim($value)) {
			throw new \InvalidArgumentException($errorMessage);
		}
		try {
			return new \DateTimeImmutable($value)->setTimezone(new \DateTimeZone('UTC'));
		} catch (\Throwable) {
			throw new \InvalidArgumentException($errorMessage);
		}
	}
}
