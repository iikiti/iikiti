<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Release\Adapter;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\Publishing\ContentPublishingStateSynchronizer;
use iikiti\CMS\Content\Publishing\ContentPublishingTypeRegistry;
use iikiti\CMS\Content\Publishing\ContentWorkflowSubject;
use iikiti\CMS\Content\Publishing\ContentWorkflowSubjectResolver;
use iikiti\CMS\Content\Publishing\Event\ContentPublishingEvent;
use iikiti\CMS\Content\Publishing\Event\ContentPublishingEvents;
use iikiti\CMS\Content\Release\Preview\ReleasePreviewOverlayBag;
use iikiti\CMS\Content\Revision\RestoreScope;
use iikiti\CMS\Content\Revision\RevisionKind;
use iikiti\CMS\Content\Revision\RevisionRecorder;
use iikiti\CMS\Content\Revision\RevisionState;
use iikiti\CMS\Content\Revision\Target\ObjectBlocksRevisionTarget;
use iikiti\CMS\DigitalAsset\Publish\DigitalAssetPublishGuardInterface;
use iikiti\CMS\Entity\AbstractDigitalAsset;
use iikiti\CMS\Entity\Content\ContentReleaseItem;
use iikiti\CMS\Entity\ContentRevision;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Event\DigitalAssetEvent;
use iikiti\CMS\Event\DigitalAssetEvents;
use iikiti\CMS\Repository\Content\ContentPublishingStateRepository;
use iikiti\CMS\Repository\ContentRevisionRepository;
use iikiti\CMS\Search\Service\IndexManager;
use iikiti\CMS\Service\DatabaseCacheManager;
use iikiti\CMS\Web\BlockEditor\Render\RenderedFragmentCache;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Release adapter for all publishable DbObject types registered in
 * {@see ContentPublishingTypeRegistry} (Pages, Templates, Shells, Lexemes,
 * ReusableBlocks, CustomContentEntries, Site Home, Digital Assets, and plugin
 * `#[PublishableObject]` subtypes such as Product).
 */
final readonly class PublishableObjectReleaseAdapter implements ReleaseItemAdapterInterface
{
	public const ADAPTER_KEY = 'publishable_object';

	/** @param iterable<DigitalAssetPublishGuardInterface> $digitalAssetPublishGuards */
	public function __construct(
		private EntityManagerInterface $entityManager,
		private ContentPublishingTypeRegistry $types,
		private ContentWorkflowSubjectResolver $subjectResolver,
		private ContentPublishingStateRepository $states,
		private ContentPublishingStateSynchronizer $synchronizer,
		private ?RevisionRecorder $revisionRecorder = null,
		private ?ContentRevisionRepository $revisions = null,
		private ?RenderedFragmentCache $fragmentCache = null,
		private ?DatabaseCacheManager $dbCache = null,
		private ?IndexManager $searchIndex = null,
		private ?EventDispatcherInterface $eventDispatcher = null,
		#[AutowireIterator('iikiti.digital_asset_publish_guard')]
		private iterable $digitalAssetPublishGuards = [],
	) {
	}

	#[\Override]
	public function getAdapterKey(): string
	{
		return self::ADAPTER_KEY;
	}

	#[\Override]
	public function getSupportedTargetTypes(): array
	{
		$supported = [];
		foreach ($this->types->all() as $def) {
			$supported[] = $def->objectType;
		}
		if (!in_array('reusable_block', $supported, true)) {
			$supported[] = 'reusable_block';
		}

		return array_values(array_unique($supported));
	}

	#[\Override]
	public function getExecutionPriority(): int
	{
		return 25;
	}

	#[\Override]
	public function isAvailableForSite(Site $site): bool
	{
		return true;
	}

	#[\Override]
	public function authorizeItem(User $actor, Site $site, string $targetType, ?int $targetId, string $operation, string $action = 'write'): void
	{
		if (null === $targetId || $targetId <= 0) {
			throw new BadRequestHttpException('Publishable object release items require a valid targetId.');
		}
		$subject = $this->resolveInSite($targetType, $targetId, $site);
		if (!$this->subjectResolver->authorizeActor($actor, $subject, $action)) {
			throw new AccessDeniedHttpException(sprintf('You do not have "%s" permission for %s #%d.', $action, $subject->objectType, $subject->objectId));
		}
	}

	#[\Override]
	public function validateAndNormalize(Site $site, ReleaseItemDraftInput $input): NormalizedReleaseItem
	{
		if (!in_array($input->operation, [ContentReleaseItem::OP_PUBLISH, ContentReleaseItem::OP_UNPUBLISH], true)) {
			throw new BadRequestHttpException('Publishable objects only support "publish" or "unpublish" operations.');
		}
		if (null === $input->targetId || $input->targetId <= 0) {
			throw new BadRequestHttpException('targetId is required for publishable object release items.');
		}

		$normalizedType = $this->types->normalizeTypeAlias($input->targetType);
		$subject = $this->resolveInSite($normalizedType, $input->targetId, $site);

		if (ContentReleaseItem::OP_UNPUBLISH === $input->operation && !$subject->typeDefinition->supportsUnpublish) {
			throw new BadRequestHttpException(sprintf('Content type "%s" does not support unpublishing.', $subject->objectType));
		}

		$pinnedRev = $input->pinnedRevisionNumber;
		if (ContentReleaseItem::OP_PUBLISH === $input->operation && null === $pinnedRev && null !== $subject->revisionTarget && null !== $this->revisionRecorder) {
			$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
			$draft = $subject->revisionTarget->snapshot($subject->object, RevisionState::Draft);
			$recorded = $this->revisionRecorder->record(
				$subject->revisionTarget->type(),
				$subject->object,
				RevisionKind::ReleasePin,
				RevisionState::Draft,
				$draft,
				$now,
			);
			$pinnedRev = $recorded?->getRevisionNumber();
			if (null === $pinnedRev && null !== $this->revisions) {
				$latest = $this->revisions->findLatestByState($subject->object->getSiteId(), $subject->revisionTarget->type(), $subject->objectId, RevisionState::Draft);
				$pinnedRev = $latest?->getRevisionNumber();
			}
		}

		return new NormalizedReleaseItem(
			adapterKey: self::ADAPTER_KEY,
			targetType: $subject->objectType,
			targetId: $subject->objectId,
			operation: $input->operation,
			stagedPayload: $input->stagedPayload,
			pinnedRevisionNumber: $pinnedRev,
			sortOrder: $input->sortOrder,
		);
	}

	#[\Override]
	public function captureBaseline(Site $site, ContentReleaseItem $item): ReleaseItemBaseline
	{
		$targetId = $item->getTargetId();
		if (null === $targetId) {
			return new ReleaseItemBaseline(null, null);
		}
		$subject = $this->resolveInSite($item->getTargetType(), $targetId, $site);
		$state = $this->states->findByObjectId($subject->objectId);
		$lastPubRev = $state?->getLastPublishedRevisionNumber();
		$isLive = $state?->isLive() ?? (true === $subject->object->isPublished());
		$visibility = $subject->object instanceof AbstractDigitalAsset ? $subject->object->getVisibility() : '';

		$fingerprint = hash('sha256', json_encode([
			'isLive' => $isLive,
			'lastPubRev' => $lastPubRev,
			'visibility' => $visibility,
		], \JSON_THROW_ON_ERROR));

		return new ReleaseItemBaseline($lastPubRev, $fingerprint);
	}

	#[\Override]
	public function detectConflict(Site $site, ContentReleaseItem $item): ?ReleaseItemConflict
	{
		$itemId = $item->getId() ?? 0;
		$targetId = $item->getTargetId();
		if (null === $targetId) {
			return new ReleaseItemConflict($itemId, self::ADAPTER_KEY, $item->getTargetType(), null, ReleaseItemConflict::CODE_TARGET_MISSING, 'Missing target ID.');
		}

		try {
			$subject = $this->resolveInSite($item->getTargetType(), $targetId, $site);
		} catch (NotFoundHttpException) {
			return new ReleaseItemConflict($itemId, self::ADAPTER_KEY, $item->getTargetType(), $targetId, ReleaseItemConflict::CODE_TARGET_MISSING, sprintf('Target %s #%d no longer exists in this site.', $item->getTargetType(), $targetId));
		}

		$currentBaseline = $this->captureBaseline($site, $item);
		if (null !== $item->getBaselineHash() && $currentBaseline->hash !== $item->getBaselineHash()) {
			return new ReleaseItemConflict(
				$itemId,
				self::ADAPTER_KEY,
				$item->getTargetType(),
				$targetId,
				ReleaseItemConflict::CODE_LIVE_DIVERGED,
				sprintf('Live state of %s #%d changed after it was added to this release.', $item->getTargetType(), $targetId),
				blocking: true,
				details: [
					'baselineRevision' => $item->getBaselineRevisionNumber(),
					'currentLiveRevision' => $currentBaseline->revisionNumber,
				],
			);
		}

		if (
			ContentReleaseItem::OP_PUBLISH === $item->getOperation() &&
			null !== $item->getPinnedRevisionNumber() &&
			null !== $subject->revisionTarget &&
			null !== $this->revisions
		) {
			$pinned = $this->revisions->findOneByNumber($subject->object->getSiteId(), $subject->revisionTarget->type(), $subject->objectId, $item->getPinnedRevisionNumber());
			if ($pinned instanceof ContentRevision) {
				$currentDraft = $subject->revisionTarget->snapshot($subject->object, RevisionState::Draft);
				if ($pinned->getContentHash() !== $currentDraft->hash()) {
					return new ReleaseItemConflict(
						$itemId,
						self::ADAPTER_KEY,
						$item->getTargetType(),
						$targetId,
						ReleaseItemConflict::CODE_DRAFT_DRIFT,
						sprintf('Draft of %s #%d was edited after revision #%d was pinned.', $item->getTargetType(), $targetId, $item->getPinnedRevisionNumber()),
						blocking: false,
						details: ['pinnedRevision' => $item->getPinnedRevisionNumber()],
					);
				}
			}
		}

		if (ContentReleaseItem::OP_PUBLISH === $item->getOperation() && $subject->object instanceof AbstractDigitalAsset) {
			foreach ($this->digitalAssetPublishGuards as $guard) {
				try {
					$guard->assertCanPublish($subject->object, null);
				} catch (\Throwable $e) {
					return new ReleaseItemConflict(
						$itemId,
						self::ADAPTER_KEY,
						$item->getTargetType(),
						$targetId,
						ReleaseItemConflict::CODE_VALIDATION_FAILED,
						$e->getMessage(),
					);
				}
			}
		}

		return null;
	}

	#[\Override]
	public function describeDiff(Site $site, ContentReleaseItem $item): array
	{
		$targetId = $item->getTargetId();
		$title = null;
		if (null !== $targetId) {
			try {
				$subject = $this->resolveInSite($item->getTargetType(), $targetId, $site);
				$title = method_exists($subject->object, 'getTitle') ?
					$subject->object->getTitle() :
					(method_exists($subject->object, 'getName') ? $subject->object->getName() : null);
			} catch (NotFoundHttpException) {
			}
		}

		return [
			'adapterKey' => self::ADAPTER_KEY,
			'targetType' => $item->getTargetType(),
			'targetId' => $targetId,
			'title' => is_string($title) ? $title : null,
			'operation' => $item->getOperation(),
			'pinnedRevisionNumber' => $item->getPinnedRevisionNumber(),
			'baselineRevisionNumber' => $item->getBaselineRevisionNumber(),
		];
	}

	#[\Override]
	public function applyPublish(Site $site, ContentReleaseItem $item, ReleaseExecutionContext $ctx): array
	{
		$targetId = $item->getTargetId();
		if (null === $targetId) {
			throw new BadRequestHttpException('Publishable object release item has no targetId.');
		}

		$subject = $this->resolveInSite($item->getTargetType(), $targetId, $site);
		$state = $this->synchronizer->getOrCreateState($subject);

		$rollbackSnapshot = [
			'wasLive' => $state->isLive(),
			'previousPublishedRevisionNumber' => $state->getLastPublishedRevisionNumber(),
			'previousLifecycleState' => $state->getLifecycleState(),
			'previousUnpublishAt' => $state->getUnpublishAt()?->format(\DateTimeInterface::ATOM),
			'previousVisibility' => $subject->object instanceof AbstractDigitalAsset ? $subject->object->getVisibility() : null,
		];

		if (ContentReleaseItem::OP_UNPUBLISH === $item->getOperation()) {
			$state->setLifecycleState('draft');
			$state->setIsLive(false);
			$state->setUnpublishedAt($ctx->now);
			$state->setPublishAt(null);
			$state->setUnpublishAt(null);
			if ($subject->object instanceof AbstractDigitalAsset) {
				$subject->object->setVisibility(AbstractDigitalAsset::VISIBILITY_PRIVATE);
			}
			$this->synchronizer->syncProjection($subject, $state);
			$this->entityManager->flush();

			$rollbackSnapshot['postPublishIsLive'] = false;
			$rollbackSnapshot['postPublishVisibility'] = $subject->object instanceof AbstractDigitalAsset ? AbstractDigitalAsset::VISIBILITY_PRIVATE : null;

			return $rollbackSnapshot;
		}

		if ($subject->object instanceof AbstractDigitalAsset) {
			foreach ($this->digitalAssetPublishGuards as $guard) {
				$guard->assertCanPublish($subject->object, $ctx->actor);
			}
		}

		$publishedRevNumber = $state->getLastPublishedRevisionNumber();
		if (null !== $subject->revisionTarget && null !== $this->revisionRecorder) {
			$pinnedRevNumber = $item->getPinnedRevisionNumber();
			if (null !== $pinnedRevNumber && null !== $this->revisions) {
				$pinned = $this->revisions->findOneByNumber($subject->object->getSiteId(), $subject->revisionTarget->type(), $subject->objectId, $pinnedRevNumber);
				if (!$pinned instanceof ContentRevision) {
					throw new ConflictHttpException(sprintf('Pinned revision #%d for %s #%d no longer exists.', $pinnedRevNumber, $subject->objectType, $subject->objectId));
				}
				// Preserve any newer uncommitted draft edits before applying the pinned revision.
				$currentDraft = $subject->revisionTarget->snapshot($subject->object, RevisionState::Draft);
				$this->revisionRecorder->captureDraft($subject->revisionTarget->type(), $subject->object, $currentDraft, $ctx->actor, $ctx->now, force: true);
				$subject->revisionTarget->applyToDraft($subject->object, $pinned->getSnapshot(), RestoreScope::Both);
			}

			if ($subject->revisionTarget instanceof ObjectBlocksRevisionTarget) {
				$subject->revisionTarget->publishChannels($subject->object, RestoreScope::Both, null);
			} else {
				$subject->revisionTarget->publishChannels($subject->object, RestoreScope::Both);
			}

			$publishedSnapshot = $subject->revisionTarget->snapshot($subject->object, RevisionState::Published);
			$recorded = $this->revisionRecorder->record(
				$subject->revisionTarget->type(),
				$subject->object,
				RevisionKind::ReleasePublish,
				RevisionState::Published,
				$publishedSnapshot,
				$ctx->now,
				$ctx->actor?->getId(),
				$ctx->actor?->getUsername(),
				sprintf('Published via release #%d (%s)', (int) $ctx->release->getId(), $ctx->release->getName()),
			);
			$publishedRevNumber = $recorded?->getRevisionNumber() ?? $publishedRevNumber;
		}

		$state->setLifecycleState('published');
		$state->setIsLive(true);
		$state->setPublishedAt($ctx->now);
		$state->setLastPublishedRevisionNumber($publishedRevNumber);
		$state->setPublishAt(null);
		$state->setScheduledRevisionNumber(null);
		$state->setReviewRevisionNumber(null);
		$state->clearScheduleErrors();

		if ($subject->object instanceof AbstractDigitalAsset) {
			$subject->object->setVisibility(AbstractDigitalAsset::VISIBILITY_PUBLIC);
		}

		$this->synchronizer->syncProjection($subject, $state);
		$this->entityManager->flush();

		$rollbackSnapshot['publishedRevisionNumber'] = $publishedRevNumber;
		$rollbackSnapshot['postPublishIsLive'] = true;
		$rollbackSnapshot['postPublishVisibility'] = $subject->object instanceof AbstractDigitalAsset ? AbstractDigitalAsset::VISIBILITY_PUBLIC : null;

		return $rollbackSnapshot;
	}

	#[\Override]
	public function applyRollback(Site $site, ContentReleaseItem $item, ReleaseExecutionContext $ctx): void
	{
		$targetId = $item->getTargetId();
		$snapshot = $item->getRollbackSnapshot();
		if (null === $targetId || null === $snapshot) {
			return;
		}

		$subject = $this->resolveInSite($item->getTargetType(), $targetId, $site);
		$state = $this->synchronizer->getOrCreateState($subject);
		$wasLive = true === ($snapshot['wasLive'] ?? false);
		$prevRev = isset($snapshot['previousPublishedRevisionNumber']) && is_int($snapshot['previousPublishedRevisionNumber']) ?
			$snapshot['previousPublishedRevisionNumber'] :
			null;

		if ($wasLive && null !== $prevRev && null !== $subject->revisionTarget && null !== $this->revisions && null !== $this->revisionRecorder) {
			$prior = $this->revisions->findOneByNumber($subject->object->getSiteId(), $subject->revisionTarget->type(), $subject->objectId, $prevRev);
			if ($prior instanceof ContentRevision) {
				$currentDraft = $subject->revisionTarget->snapshot($subject->object, RevisionState::Draft);
				$this->revisionRecorder->captureDraft($subject->revisionTarget->type(), $subject->object, $currentDraft, $ctx->actor, $ctx->now, force: true);
				$subject->revisionTarget->applyToDraft($subject->object, $prior->getSnapshot(), RestoreScope::Both);
				if ($subject->revisionTarget instanceof ObjectBlocksRevisionTarget) {
					$subject->revisionTarget->publishChannels($subject->object, RestoreScope::Both, null);
				} else {
					$subject->revisionTarget->publishChannels($subject->object, RestoreScope::Both);
				}
				$this->revisionRecorder->record(
					$subject->revisionTarget->type(),
					$subject->object,
					RevisionKind::ReleaseRollback,
					RevisionState::Published,
					$prior->getSnapshot(),
					$ctx->now,
					$ctx->actor?->getId(),
					$ctx->actor?->getUsername(),
					sprintf('Rolled back release #%d (%s)', (int) $ctx->release->getId(), $ctx->release->getName()),
				);
			}
		}

		$state->setIsLive($wasLive);
		$state->setLifecycleState(is_string($snapshot['previousLifecycleState'] ?? null) ? $snapshot['previousLifecycleState'] : ($wasLive ? 'published' : 'draft'));
		$state->setLastPublishedRevisionNumber($prevRev);
		if (is_string($snapshot['previousUnpublishAt'] ?? null) && '' !== $snapshot['previousUnpublishAt']) {
			$state->setUnpublishAt(new \DateTimeImmutable($snapshot['previousUnpublishAt']));
		} else {
			$state->setUnpublishAt(null);
		}
		if ($subject->object instanceof AbstractDigitalAsset && is_string($snapshot['previousVisibility'] ?? null)) {
			$subject->object->setVisibility($snapshot['previousVisibility']);
		}

		$this->synchronizer->syncProjection($subject, $state);
		$this->entityManager->flush();
	}

	#[\Override]
	public function detectPostReleaseDivergence(Site $site, ContentReleaseItem $item): ?ReleaseItemConflict
	{
		$targetId = $item->getTargetId();
		$snapshot = $item->getRollbackSnapshot();
		if (null === $targetId || null === $snapshot) {
			return null;
		}
		$state = $this->states->findByObjectId($targetId);
		$publishedRev = $snapshot['publishedRevisionNumber'] ?? null;
		if (is_int($publishedRev) && null !== $state && $state->getLastPublishedRevisionNumber() !== $publishedRev) {
			return new ReleaseItemConflict(
				$item->getId() ?? 0,
				self::ADAPTER_KEY,
				$item->getTargetType(),
				$targetId,
				ReleaseItemConflict::CODE_POST_RELEASE_DIVERGED,
				sprintf('Target %s #%d was republished (rev #%s) after this release (rev #%d).', $item->getTargetType(), $targetId, (string) $state->getLastPublishedRevisionNumber(), $publishedRev),
			);
		}
		if (is_bool($snapshot['postPublishIsLive'] ?? null) && null !== $state && $state->isLive() !== $snapshot['postPublishIsLive']) {
			return new ReleaseItemConflict(
				$item->getId() ?? 0,
				self::ADAPTER_KEY,
				$item->getTargetType(),
				$targetId,
				ReleaseItemConflict::CODE_POST_RELEASE_DIVERGED,
				sprintf('Live state of %s #%d changed after this release.', $item->getTargetType(), $targetId),
			);
		}

		return null;
	}

	#[\Override]
	public function afterCommit(Site $site, ContentReleaseItem $item, string $phase, ReleaseExecutionContext $ctx): void
	{
		$targetId = $item->getTargetId();
		if (null === $targetId) {
			return;
		}
		try {
			$subject = $this->resolveInSite($item->getTargetType(), $targetId, $site);
		} catch (NotFoundHttpException) {
			return;
		}

		$this->fragmentCache?->invalidateCmsDependencies();
		$this->dbCache?->invalidate($subject->object::class);

		$state = $this->states->findByObjectId($subject->objectId);
		$isLive = $state?->isLive() ?? (true === $subject->object->isPublished());
		if ($isLive) {
			$this->searchIndex?->reindexObject($subject->object, $subject->objectType);
		} else {
			$this->searchIndex?->removeFromIndexes($subject->object, $subject->objectType, $subject->objectId);
		}

		if ($subject->object instanceof AbstractDigitalAsset) {
			$this->eventDispatcher?->dispatch(new DigitalAssetEvent($subject->object), DigitalAssetEvents::UPDATED);
		}

		$eventName = $isLive ? ContentPublishingEvents::PUBLISHED : ContentPublishingEvents::UNPUBLISHED;
		$this->eventDispatcher?->dispatch(
			new ContentPublishingEvent(
				objectType: $subject->objectType,
				objectId: $subject->objectId,
				siteId: (int) $subject->object->getSiteId(),
				lifecycleState: $state?->getLifecycleState() ?? ($isLive ? 'published' : 'draft'),
				slug: method_exists($subject->object, 'getSlug') && is_string($subject->object->getSlug()) ? $subject->object->getSlug() : null,
				title: method_exists($subject->object, 'getTitle') && is_string($subject->object->getTitle()) ? $subject->object->getTitle() : null,
				revisionNumber: $state?->getLastPublishedRevisionNumber(),
				scheduledAt: null,
				actorId: null !== $ctx->actor?->getId() ? (int) $ctx->actor->getId() : null,
				wasScheduled: $ctx->isScheduled,
			),
			$eventName,
		);
	}

	#[\Override]
	public function buildPreviewOverlay(Site $site, ContentReleaseItem $item, ReleasePreviewOverlayBag $bag): void
	{
		$targetId = $item->getTargetId();
		if (null === $targetId) {
			return;
		}

		try {
			$subject = $this->resolveInSite($item->getTargetType(), $targetId, $site);
		} catch (NotFoundHttpException) {
			return;
		}

		if ($subject->object instanceof AbstractDigitalAsset) {
			$bag->setDigitalAssetVisible($subject->objectId, ContentReleaseItem::OP_PUBLISH === $item->getOperation());

			return;
		}

		if (ContentReleaseItem::OP_UNPUBLISH === $item->getOperation()) {
			$bag->excludeObjectId($subject->objectId);

			return;
		}

		$bag->includeObjectId($subject->objectId);

		if (null !== $subject->revisionTarget) {
			$snapshot = null;
			if (null !== $item->getPinnedRevisionNumber() && null !== $this->revisions) {
				$rev = $this->revisions->findOneByNumber($subject->object->getSiteId(), $subject->revisionTarget->type(), $subject->objectId, $item->getPinnedRevisionNumber());
				$snapshot = $rev?->getSnapshot();
			}
			$snapshot ??= $subject->revisionTarget->snapshot($subject->object, RevisionState::Draft);
			$bag->setObjectSnapshot($subject->objectType, $subject->objectId, $snapshot);
		}
	}

	private function resolveInSite(string $type, int $id, Site $site): ContentWorkflowSubject
	{
		$normalized = $this->types->normalizeTypeAlias($type);
		$subject = $this->subjectResolver->resolve($normalized.':'.$id);
		if (!$subject instanceof ContentWorkflowSubject || !$this->subjectResolver->isAllowedInSite($subject, $site)) {
			throw new NotFoundHttpException(sprintf('Publishable target %s #%d not found in site #%d.', $normalized, $id, (int) $site->getId()));
		}

		return $subject;
	}
}
