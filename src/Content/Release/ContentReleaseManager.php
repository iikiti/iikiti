<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Release;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Content\Release\Adapter\ReleaseItemAdapterRegistry;
use iikiti\CMS\Content\Release\Adapter\ReleaseItemDraftInput;
use iikiti\CMS\Entity\Content\ContentReleaseExecution;
use iikiti\CMS\Entity\Content\ContentReleaseItem;
use iikiti\CMS\Entity\Object\ContentRelease;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Repository\Content\ContentReleaseExecutionRepository;
use iikiti\CMS\Repository\Content\ContentReleaseItemRepository;
use iikiti\CMS\Repository\Object\ContentReleaseRepository;
use iikiti\CMS\Security\PermissionChecker;
use iikiti\CMS\Workflow\Policy\WorkflowAccessPolicy;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Primary API-first application service for managing Coordinated Content Releases,
 * staged items, conflict resolution, single-gate transitions, atomic publish, and rollback.
 */
final readonly class ContentReleaseManager
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private ContentReleaseRepository $releases,
		private ContentReleaseItemRepository $items,
		private ContentReleaseExecutionRepository $executions,
		private ReleaseItemAdapterRegistry $adapters,
		private ReleaseConflictDetector $conflictDetector,
		private ReleasePublisher $publisher,
		private ReleaseRollbackService $rollbackService,
		private PermissionChecker $permissionChecker,
		private WorkflowAccessPolicy $accessPolicy,
		private ?AuditRecorder $auditRecorder = null,
	) {
	}

	/** @return list<array<string, mixed>> */
	public function listReleases(Site $site, User $actor, ?string $status = null, int $limit = 50, int $offset = 0): array
	{
		$this->assertCanManageSite($actor, $site);
		$siteId = (int) $site->getId();
		$rows = $this->releases->findForSite($siteId, $status, $limit, $offset);
		$ids = array_map(static fn (ContentRelease $r): int => (int) $r->getId(), $rows);
		$counts = $this->items->countByReleaseIds($ids);

		$result = [];
		foreach ($rows as $release) {
			$result[] = $this->serializeSummary($release, $counts[(int) $release->getId()] ?? 0);
		}

		return $result;
	}

	public function countReleases(Site $site, User $actor, ?string $status = null): int
	{
		$this->assertCanManageSite($actor, $site);

		return $this->releases->countForSite((int) $site->getId(), $status);
	}

	/** @return array{activeRelease: array{id: int, name: string, status: string, itemId: int}|null, draftReleases: list<array{id: int, name: string, itemCount: int}>} */
	public function getTargetReleaseSummary(string $targetType, int $targetId, Site $site, User $actor): array
	{
		$this->assertCanManageSite($actor, $site);
		$siteId = (int) $site->getId();
		$adapter = $this->adapters->getForTargetType($targetType);
		$activeRelease = null;

		if (null !== $adapter) {
			$activeItem = $this->items->findActiveForTarget($siteId, $adapter->getAdapterKey(), strtolower(trim($targetType)), $targetId);
			if (null !== $activeItem) {
				$rel = $this->releases->findByIdForSite($activeItem->getReleaseId(), $siteId);
				if (null !== $rel) {
					$activeRelease = [
						'id' => (int) $rel->getId(),
						'name' => $rel->getName(),
						'status' => $rel->getReleaseStatus(),
						'itemId' => (int) $activeItem->getId(),
					];
				}
			}
		}

		$drafts = $this->releases->findForSite($siteId, ContentRelease::STATUS_DRAFT, 50, 0);
		$draftIds = array_map(static fn (ContentRelease $r): int => (int) $r->getId(), $drafts);
		$counts = $this->items->countByReleaseIds($draftIds);
		$draftReleases = [];
		foreach ($drafts as $d) {
			$id = (int) $d->getId();
			$draftReleases[] = [
				'id' => $id,
				'name' => $d->getName(),
				'itemCount' => $counts[$id] ?? 0,
			];
		}

		return [
			'activeRelease' => $activeRelease,
			'draftReleases' => $draftReleases,
		];
	}

	/**
	 * @param list<string> $tags
	 *
	 * @return array<string, mixed>
	 */
	public function createRelease(Site $site, User $actor, string $name, string $description = '', ?string $scheduledAt = null, array $tags = []): array
	{
		$this->assertCanManageSite($actor, $site);
		$trimmed = trim($name);
		if ('' === $trimmed) {
			throw new BadRequestHttpException('Release name is required.');
		}

		$release = new ContentRelease();
		$release->setProperties(new ArrayCollection());
		$release->setSiteId((int) $site->getId());
		$release->setCreatorId((int) ($actor->getId() ?? 0));
		$release->setCreatedDate(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
		$release->setName($trimmed);
		$release->setDescription($description);
		$release->setTags($tags);
		$release->setReleaseSlug($this->slugify($trimmed));
		$release->setReleaseStatus(ContentRelease::STATUS_DRAFT);
		if (null !== $scheduledAt && '' !== trim($scheduledAt)) {
			$release->setReleaseScheduledAt($this->parseDateTime($scheduledAt));
		}

		$this->entityManager->persist($release);
		$this->entityManager->flush();

		$this->auditRecorder?->record(
			summary: sprintf('Created content release #%d "%s"', (int) $release->getId(), $release->getName()),
			action: 'release_created',
			objectType: 'ContentRelease',
			objectId: (int) $release->getId(),
			details: ['name' => $release->getName()],
			siteId: (int) $site->getId(),
		);

		return $this->serializeDetail($release, $site, $actor);
	}

	/** @return array<string, mixed> */
	public function getRelease(int $releaseId, Site $site, User $actor): array
	{
		$this->assertCanManageSite($actor, $site);
		$release = $this->requireRelease($releaseId, $site);

		return $this->serializeDetail($release, $site, $actor);
	}

	/**
	 * @param array<string, mixed> $updates
	 *
	 * @return array<string, mixed>
	 */
	public function updateRelease(int $releaseId, Site $site, User $actor, array $updates): array
	{
		$this->assertCanManageSite($actor, $site);
		$release = $this->requireRelease($releaseId, $site);
		if (!$release->isEditable()) {
			throw new ConflictHttpException('Only draft releases can be modified.');
		}

		if (is_string($updates['name'] ?? null) && '' !== trim($updates['name'])) {
			$release->setName($updates['name']);
			$release->setReleaseSlug($this->slugify($updates['name']));
		}
		if (is_string($updates['description'] ?? null)) {
			$release->setDescription($updates['description']);
		}
		if (is_array($updates['tags'] ?? null)) {
			/** @var list<string> $tags */
			$tags = array_values(array_filter($updates['tags'], 'is_string'));
			$release->setTags($tags);
		}
		if (array_key_exists('scheduledAt', $updates)) {
			$raw = $updates['scheduledAt'];
			$release->setReleaseScheduledAt(is_string($raw) && '' !== trim($raw) ? $this->parseDateTime($raw) : null);
		}

		$this->entityManager->flush();

		$this->auditRecorder?->record(
			summary: sprintf('Updated content release #%d "%s"', (int) $release->getId(), $release->getName()),
			action: 'release_updated',
			objectType: 'ContentRelease',
			objectId: (int) $release->getId(),
			details: ['fields' => array_keys($updates)],
			siteId: (int) $site->getId(),
		);

		return $this->serializeDetail($release, $site, $actor);
	}

	public function deleteRelease(int $releaseId, Site $site, User $actor): void
	{
		$this->assertCanPublishSite($actor, $site);
		$release = $this->requireRelease($releaseId, $site);
		if (!in_array($release->getReleaseStatus(), [ContentRelease::STATUS_DRAFT, ContentRelease::STATUS_CANCELLED], true)) {
			throw new ConflictHttpException('Only draft or cancelled releases can be deleted.');
		}

		$name = $release->getName();
		$this->entityManager->remove($release);
		$this->entityManager->flush();

		$this->auditRecorder?->record(
			summary: sprintf('Deleted content release #%d "%s"', $releaseId, $name),
			action: 'deleted',
			objectType: 'ContentRelease',
			objectId: $releaseId,
			details: ['name' => $name],
			siteId: (int) $site->getId(),
		);
	}

	/** @return array<string, mixed> */
	public function addItem(int $releaseId, Site $site, User $actor, ReleaseItemDraftInput $input, ?string $adapterKey = null): array
	{
		$this->assertCanManageSite($actor, $site);
		$release = $this->requireRelease($releaseId, $site);
		if (!$release->isEditable()) {
			throw new ConflictHttpException('Items can only be added while the release is in draft status.');
		}

		$adapter = null !== $adapterKey && '' !== trim($adapterKey) ?
			$this->adapters->getByKey($adapterKey) :
			$this->adapters->getForTargetType($input->targetType);
		if (null === $adapter || !$adapter->isAvailableForSite($site)) {
			throw new BadRequestHttpException(sprintf('No active release adapter found for target type "%s".', $input->targetType));
		}

		$normalized = $adapter->validateAndNormalize($site, $input);
		$adapter->authorizeItem($actor, $site, $normalized->targetType, $normalized->targetId, $normalized->operation, 'write');

		if (null !== $normalized->targetId) {
			$existing = $this->items->findActiveForTarget((int) $site->getId(), $normalized->adapterKey, $normalized->targetType, $normalized->targetId);
			if (null !== $existing) {
				throw new ConflictHttpException(sprintf('Target %s #%d is already assigned to another active release in this site.', $normalized->targetType, $normalized->targetId));
			}
		}

		$item = new ContentReleaseItem(
			(int) $release->getId(),
			(int) $site->getId(),
			$normalized->adapterKey,
			$normalized->targetType,
			$normalized->targetId,
			$normalized->operation,
			$normalized->stagedPayload,
			$normalized->sortOrder,
		);
		$item->setPinnedRevisionNumber($normalized->pinnedRevisionNumber);
		$baseline = $adapter->captureBaseline($site, $item);
		$item->setBaselineRevisionNumber($baseline->revisionNumber);
		$item->setBaselineHash($baseline->hash);

		try {
			$this->entityManager->persist($item);
			$this->entityManager->flush();
		} catch (UniqueConstraintViolationException) {
			throw new ConflictHttpException(sprintf('Target %s #%d is already assigned to another active release in this site.', $normalized->targetType, (int) $normalized->targetId));
		}

		return $this->serializeItem($item);
	}

	/**
	 * @param array<string, mixed> $updates
	 *
	 * @return array<string, mixed>
	 */
	public function updateItem(int $releaseId, int $itemId, Site $site, User $actor, array $updates): array
	{
		$this->assertCanManageSite($actor, $site);
		$release = $this->requireRelease($releaseId, $site);
		if (!$release->isEditable()) {
			throw new ConflictHttpException('Items can only be edited, re-pinned, or updated while the release is in draft status.');
		}
		$item = $this->requireItem($releaseId, $itemId);

		$adapter = $this->adapters->getByKey($item->getAdapterKey());
		if (null === $adapter) {
			throw new BadRequestHttpException(sprintf('Adapter "%s" is unavailable.', $item->getAdapterKey()));
		}
		$adapter->authorizeItem($actor, $site, $item->getTargetType(), $item->getTargetId(), $item->getOperation(), 'write');

		$action = is_string($updates['action'] ?? null) ? $updates['action'] : null;
		if ('repin' === $action) {
			$normalized = $adapter->validateAndNormalize($site, new ReleaseItemDraftInput(
				targetType: $item->getTargetType(),
				targetId: $item->getTargetId(),
				operation: $item->getOperation(),
				stagedPayload: $item->getStagedPayload(),
				pinnedRevisionNumber: null,
				sortOrder: $item->getSortOrder(),
			));
			$item->setPinnedRevisionNumber($normalized->pinnedRevisionNumber);
			$baseline = $adapter->captureBaseline($site, $item);
			$item->setBaselineRevisionNumber($baseline->revisionNumber);
			$item->setBaselineHash($baseline->hash);
			$this->entityManager->flush();

			$this->auditRecorder?->record(
				summary: sprintf('Re-pinned item #%d in release #%d', $itemId, $releaseId),
				action: 'release_updated',
				objectType: 'ContentRelease',
				objectId: $releaseId,
				details: ['itemId' => $itemId, 'action' => 'repin'],
				siteId: (int) $site->getId(),
			);

			return $this->serializeItem($item);
		}

		if ('accept_baseline' === $action) {
			$baseline = $adapter->captureBaseline($site, $item);
			$item->setBaselineRevisionNumber($baseline->revisionNumber);
			$item->setBaselineHash($baseline->hash);
			$this->entityManager->flush();

			$this->auditRecorder?->record(
				summary: sprintf('Accepted live baseline for item #%d in release #%d', $itemId, $releaseId),
				action: 'release_updated',
				objectType: 'ContentRelease',
				objectId: $releaseId,
				details: ['itemId' => $itemId, 'action' => 'accept_baseline'],
				siteId: (int) $site->getId(),
			);

			return $this->serializeItem($item);
		}

		if (is_int($updates['sortOrder'] ?? null)) {
			$item->setSortOrder($updates['sortOrder']);
		}
		if (array_key_exists('stagedPayload', $updates) && (is_array($updates['stagedPayload']) || null === $updates['stagedPayload'])) {
			$normalized = $adapter->validateAndNormalize($site, new ReleaseItemDraftInput(
				targetType: $item->getTargetType(),
				targetId: $item->getTargetId(),
				operation: $item->getOperation(),
				stagedPayload: $updates['stagedPayload'],
				pinnedRevisionNumber: $item->getPinnedRevisionNumber(),
				sortOrder: $item->getSortOrder(),
			));
			$item->setStagedPayload($normalized->stagedPayload);
		}
		$this->entityManager->flush();

		$this->auditRecorder?->record(
			summary: sprintf('Updated item #%d in release #%d', $itemId, $releaseId),
			action: 'release_updated',
			objectType: 'ContentRelease',
			objectId: $releaseId,
			details: ['itemId' => $itemId],
			siteId: (int) $site->getId(),
		);

		return $this->serializeItem($item);
	}

	public function removeItem(int $releaseId, int $itemId, Site $site, User $actor): void
	{
		$this->assertCanManageSite($actor, $site);
		$release = $this->requireRelease($releaseId, $site);
		if (!$release->isEditable()) {
			throw new ConflictHttpException('Items can only be removed while the release is in draft status.');
		}
		$item = $this->requireItem($releaseId, $itemId);
		$adapter = $this->adapters->getByKey($item->getAdapterKey());
		$adapter?->authorizeItem($actor, $site, $item->getTargetType(), $item->getTargetId(), $item->getOperation(), 'write');

		$this->entityManager->remove($item);
		$this->entityManager->flush();

		$this->auditRecorder?->record(
			summary: sprintf('Removed item #%d from release #%d', $itemId, $releaseId),
			action: 'release_updated',
			objectType: 'ContentRelease',
			objectId: $releaseId,
			details: ['itemId' => $itemId, 'removed' => true],
			siteId: (int) $site->getId(),
		);
	}

	/** @return list<array<string, mixed>> */
	public function getDiff(int $releaseId, Site $site, User $actor): array
	{
		$this->assertCanManageSite($actor, $site);
		$this->requireRelease($releaseId, $site);

		$diffs = [];
		foreach ($this->items->findForRelease($releaseId) as $item) {
			$adapter = $this->adapters->getByKey($item->getAdapterKey());
			$diffs[] = null !== $adapter ? $adapter->describeDiff($site, $item) : $this->serializeItem($item);
		}

		return $diffs;
	}

	/** @return list<array<string, mixed>> */
	public function getConflicts(int $releaseId, Site $site, User $actor): array
	{
		$this->assertCanManageSite($actor, $site);
		$release = $this->requireRelease($releaseId, $site);
		$conflicts = $this->conflictDetector->detectForRelease($release, $site, $actor, checkPublishPermissions: true);

		return array_map(static fn ($c): array => $c->toArray(), $conflicts);
	}

	/**
	 * @param array<string, mixed> $payload
	 *
	 * @return array<string, mixed>
	 */
	public function applyTransition(int $releaseId, Site $site, User $actor, string $transition, array $payload = []): array
	{
		$this->assertCanManageSite($actor, $site);
		$release = $this->requireRelease($releaseId, $site);
		$status = $release->getReleaseStatus();

		match ($transition) {
			'submit_for_review' => $this->transitionSubmitForReview($release, $site, $actor, $status),
			'request_changes', 'return_to_draft' => $this->transitionReturnToDraft($release, $status),
			'approve' => $this->transitionApprove($release, $site, $actor, $status),
			'schedule', 'reschedule' => $this->transitionSchedule($release, $site, $actor, $status, $payload),
			'cancel_schedule' => $this->transitionCancelSchedule($release, $status),
			'publish_now' => $this->transitionPublishNow($release, $site, $actor, $status),
			'cancel' => $this->transitionCancel($release, $status),
			'archive' => $this->transitionArchive($release, $status),
			default => throw new BadRequestHttpException(sprintf('Unknown release transition "%s".', $transition)),
		};

		return $this->serializeDetail($release, $site, $actor);
	}

	/** @return array<string, mixed> */
	public function rollbackRelease(int $releaseId, Site $site, User $actor, bool $force = false, string $reason = ''): array
	{
		$this->assertCanPublishSite($actor, $site);
		if ($force && !$this->accessPolicy->isGlobalAdmin($actor) && !$this->accessPolicy->canManageSite($actor, $site)) {
			throw new AccessDeniedHttpException('Only site managers or global administrators can force-rollback a diverged release.');
		}
		$release = $this->requireRelease($releaseId, $site);
		$execution = $this->rollbackService->rollback($release, $site, $actor, $force, $reason);

		return [
			'release' => $this->serializeDetail($release, $site, $actor),
			'execution' => $this->serializeExecution($execution),
		];
	}

	private function transitionSubmitForReview(ContentRelease $release, Site $site, User $actor, string $status): void
	{
		if (ContentRelease::STATUS_DRAFT !== $status) {
			throw new ConflictHttpException('Only draft releases can be submitted for review.');
		}
		$blocking = $this->conflictDetector->blockingOnly($this->conflictDetector->detectForRelease($release, $site, $actor));
		if ([] !== $blocking) {
			throw new ConflictHttpException(sprintf('Cannot submit release for review: %s', $blocking[0]->message));
		}
		$release->setReleaseStatus(ContentRelease::STATUS_IN_REVIEW);
		$release->setProperty('submitted_by_user_id', (int) $actor->getId());
		$this->entityManager->flush();

		$this->auditRecorder?->record(
			summary: sprintf('Submitted content release #%d "%s" for review', (int) $release->getId(), $release->getName()),
			action: 'release_updated',
			objectType: 'ContentRelease',
			objectId: (int) $release->getId(),
			details: ['transition' => 'submit_for_review'],
			siteId: (int) $site->getId(),
		);
	}

	private function transitionReturnToDraft(ContentRelease $release, string $status): void
	{
		if (!in_array($status, [ContentRelease::STATUS_IN_REVIEW, ContentRelease::STATUS_APPROVED, ContentRelease::STATUS_SCHEDULED], true)) {
			throw new ConflictHttpException('Release cannot be returned to draft from its current status.');
		}
		$release->setReleaseStatus(ContentRelease::STATUS_DRAFT);
		$release->setReleaseScheduledAt(null);
		$this->entityManager->flush();

		$this->auditRecorder?->record(
			summary: sprintf('Returned content release #%d "%s" to draft', (int) $release->getId(), $release->getName()),
			action: 'release_updated',
			objectType: 'ContentRelease',
			objectId: (int) $release->getId(),
			details: ['transition' => 'return_to_draft'],
			siteId: (int) $release->getSiteId(),
		);
	}

	private function transitionApprove(ContentRelease $release, Site $site, User $actor, string $status): void
	{
		$this->assertCanPublishSite($actor, $site);
		if (ContentRelease::STATUS_IN_REVIEW !== $status) {
			throw new ConflictHttpException('Only releases in review can be approved.');
		}
		// Enforce separation of duties: submitter cannot self-approve their own release.
		$submitterId = $release->getProperties()->get('submitted_by_user_id')?->getValue();
		if (null !== $submitterId && (string) $submitterId === (string) $actor->getId()) {
			throw new AccessDeniedHttpException('Separation of duties: the user who submitted a release for review cannot approve it.');
		}

		$blocking = $this->conflictDetector->blockingOnly($this->conflictDetector->detectForRelease($release, $site, $actor, checkPublishPermissions: true));
		if ([] !== $blocking) {
			throw new ConflictHttpException(sprintf('Cannot approve release: %s', $blocking[0]->message));
		}
		$release->setReleaseStatus(ContentRelease::STATUS_APPROVED);
		$release->setProperty('approved_by_user_id', (int) $actor->getId());
		$this->entityManager->flush();

		$this->auditRecorder?->record(
			summary: sprintf('Approved content release #%d "%s"', (int) $release->getId(), $release->getName()),
			action: 'release_updated',
			objectType: 'ContentRelease',
			objectId: (int) $release->getId(),
			details: ['transition' => 'approve'],
			siteId: (int) $site->getId(),
		);
	}

	/** @param array<string, mixed> $payload */
	private function transitionSchedule(ContentRelease $release, Site $site, User $actor, string $status, array $payload): void
	{
		$this->assertCanPublishSite($actor, $site);
		if (!in_array($status, [ContentRelease::STATUS_APPROVED, ContentRelease::STATUS_SCHEDULED], true)) {
			throw new ConflictHttpException('Release must be approved before scheduling.');
		}
		$raw = $payload['scheduledAt'] ?? $payload['publishAt'] ?? null;
		if (!is_string($raw) || '' === trim($raw)) {
			throw new BadRequestHttpException('scheduledAt (ISO-8601) is required.');
		}
		$scheduledAt = $this->parseDateTime($raw);
		if ($scheduledAt < new \DateTimeImmutable('-60 seconds', new \DateTimeZone('UTC'))) {
			throw new BadRequestHttpException('scheduledAt must be in the future.');
		}

		$blocking = $this->conflictDetector->blockingOnly($this->conflictDetector->detectForRelease($release, $site, $actor, checkPublishPermissions: true));
		if ([] !== $blocking) {
			throw new ConflictHttpException(sprintf('Cannot schedule release: %s', $blocking[0]->message));
		}

		$release->setReleaseScheduledAt($scheduledAt);
		$release->setReleaseStatus(ContentRelease::STATUS_SCHEDULED);
		$this->entityManager->flush();

		$this->auditRecorder?->record(
			summary: sprintf('Scheduled content release #%d "%s" for %s', (int) $release->getId(), $release->getName(), $scheduledAt->format(\DateTimeInterface::ATOM)),
			action: 'release_updated',
			objectType: 'ContentRelease',
			objectId: (int) $release->getId(),
			details: ['transition' => 'schedule', 'scheduledAt' => $scheduledAt->format(\DateTimeInterface::ATOM)],
			siteId: (int) $site->getId(),
		);
	}

	private function transitionCancelSchedule(ContentRelease $release, string $status): void
	{
		if (ContentRelease::STATUS_SCHEDULED !== $status) {
			throw new ConflictHttpException('Only scheduled releases can have their schedule cancelled.');
		}
		$release->setReleaseScheduledAt(null);
		$release->setReleaseStatus(ContentRelease::STATUS_APPROVED);
		$this->entityManager->flush();

		$this->auditRecorder?->record(
			summary: sprintf('Cancelled schedule for content release #%d "%s"', (int) $release->getId(), $release->getName()),
			action: 'release_updated',
			objectType: 'ContentRelease',
			objectId: (int) $release->getId(),
			details: ['transition' => 'cancel_schedule'],
			siteId: (int) $release->getSiteId(),
		);
	}

	private function transitionPublishNow(ContentRelease $release, Site $site, User $actor, string $status): void
	{
		$this->assertCanPublishSite($actor, $site);
		if (!in_array($status, [ContentRelease::STATUS_APPROVED, ContentRelease::STATUS_SCHEDULED], true)) {
			throw new ConflictHttpException('Release must be approved before publishing.');
		}
		$this->publisher->publish($release, $site, $actor, isScheduled: false);
	}

	private function transitionCancel(ContentRelease $release, string $status): void
	{
		if (!in_array($status, ContentRelease::ACTIVE_STATUSES, true)) {
			throw new ConflictHttpException('Only active releases can be cancelled.');
		}
		foreach ($this->items->findForRelease((int) $release->getId()) as $item) {
			$item->setIsActive(false);
		}
		$release->setReleaseStatus(ContentRelease::STATUS_CANCELLED);
		$release->setReleaseScheduledAt(null);
		$this->entityManager->flush();

		$this->auditRecorder?->record(
			summary: sprintf('Cancelled content release #%d "%s"', (int) $release->getId(), $release->getName()),
			action: 'release_updated',
			objectType: 'ContentRelease',
			objectId: (int) $release->getId(),
			details: ['transition' => 'cancel'],
			siteId: (int) $release->getSiteId(),
		);
	}

	private function transitionArchive(ContentRelease $release, string $status): void
	{
		if (!in_array($status, [ContentRelease::STATUS_PUBLISHED, ContentRelease::STATUS_ROLLED_BACK, ContentRelease::STATUS_CANCELLED], true)) {
			throw new ConflictHttpException('Only published, rolled back, or cancelled releases can be archived.');
		}
		$release->setReleaseStatus(ContentRelease::STATUS_ARCHIVED);
		$this->entityManager->flush();

		$this->auditRecorder?->record(
			summary: sprintf('Archived content release #%d "%s"', (int) $release->getId(), $release->getName()),
			action: 'archived',
			objectType: 'ContentRelease',
			objectId: (int) $release->getId(),
			details: ['transition' => 'archive'],
			siteId: (int) $release->getSiteId(),
		);
	}

	private function requireRelease(int $releaseId, Site $site): ContentRelease
	{
		$release = $this->releases->findByIdForSite($releaseId, (int) $site->getId());
		if (null === $release) {
			throw new NotFoundHttpException('Content release not found.');
		}

		return $release;
	}

	private function requireItem(int $releaseId, int $itemId): ContentReleaseItem
	{
		$item = $this->items->find($itemId);
		if (!$item instanceof ContentReleaseItem || $item->getReleaseId() !== $releaseId) {
			throw new NotFoundHttpException('Release item not found.');
		}

		return $item;
	}

	private function assertCanManageSite(User $actor, Site $site): void
	{
		if ($this->accessPolicy->isGlobalAdmin($actor) || $this->accessPolicy->canManageSite($actor, $site) || $this->permissionChecker->canAccess($actor, 'Page', 'write')) {
			return;
		}
		throw new AccessDeniedHttpException('You do not have permission to manage content releases for this site.');
	}

	private function assertCanPublishSite(User $actor, Site $site): void
	{
		if ($this->accessPolicy->isGlobalAdmin($actor) || $this->accessPolicy->canManageSite($actor, $site) || $this->permissionChecker->canAccess($actor, 'Page', 'publish')) {
			return;
		}
		throw new AccessDeniedHttpException('You do not have permission to approve, schedule, publish, delete, or roll back content releases for this site.');
	}

	/** @return array<string, mixed> */
	private function serializeSummary(ContentRelease $release, ?int $itemCount = null): array
	{
		return [
			'id' => (int) $release->getId(),
			'siteId' => (int) $release->getSiteId(),
			'name' => $release->getName(),
			'slug' => $release->getReleaseSlug(),
			'description' => $release->getDescription(),
			'tags' => $release->getTags(),
			'status' => $release->getReleaseStatus(),
			'scheduledAt' => $release->getReleaseScheduledAt()?->format(\DateTimeInterface::ATOM),
			'publishedAt' => $release->getReleasePublishedAt()?->format(\DateTimeInterface::ATOM),
			'rolledBackAt' => $release->getReleaseRolledBackAt()?->format(\DateTimeInterface::ATOM),
			'rollbackAvailable' => $release->isRollbackAvailable(),
			'itemCount' => $itemCount ?? $this->items->countForRelease((int) $release->getId()),
			'createdAt' => $release->getCreatedDate()?->format(\DateTimeInterface::ATOM),
		];
	}

	/** @return array<string, mixed> */
	private function serializeDetail(ContentRelease $release, Site $site, User $actor): array
	{
		$releaseId = (int) $release->getId();
		$summary = $this->serializeSummary($release);
		$summary['items'] = array_map(fn (ContentReleaseItem $i): array => $this->serializeItem($i), $this->items->findForRelease($releaseId));
		$summary['executions'] = array_map(fn (ContentReleaseExecution $e): array => $this->serializeExecution($e), $this->executions->findForRelease($releaseId));
		$summary['conflicts'] = $release->isPreviewable() ?
			array_map(static fn ($c): array => $c->toArray(), $this->conflictDetector->detectForRelease($release, $site, $actor)) :
			[];

		return $summary;
	}

	/** @return array<string, mixed> */
	private function serializeItem(ContentReleaseItem $item): array
	{
		return [
			'id' => $item->getId(),
			'releaseId' => $item->getReleaseId(),
			'adapterKey' => $item->getAdapterKey(),
			'targetType' => $item->getTargetType(),
			'targetId' => $item->getTargetId(),
			'operation' => $item->getOperation(),
			'pinnedRevisionNumber' => $item->getPinnedRevisionNumber(),
			'baselineRevisionNumber' => $item->getBaselineRevisionNumber(),
			'stagedPayload' => $item->getStagedPayload(),
			'isActive' => $item->isActive(),
			'sortOrder' => $item->getSortOrder(),
			'updatedAt' => $item->getUpdatedAt()->format(\DateTimeInterface::ATOM),
		];
	}

	/** @return array<string, mixed> */
	private function serializeExecution(ContentReleaseExecution $exec): array
	{
		return [
			'id' => $exec->getId(),
			'action' => $exec->getAction(),
			'status' => $exec->getStatus(),
			'actorId' => $exec->getActorId(),
			'startedAt' => $exec->getStartedAt()->format(\DateTimeInterface::ATOM),
			'completedAt' => $exec->getCompletedAt()?->format(\DateTimeInterface::ATOM),
			'itemResults' => $exec->getItemResults(),
			'errorMessage' => $exec->getErrorMessage(),
		];
	}

	private function slugify(string $name): string
	{
		$slug = strtolower((string) preg_replace('/[^a-zA-Z0-9]+/', '-', trim($name)));
		$slug = trim($slug, '-');

		return '' !== $slug ? mb_substr($slug, 0, 128) : 'release-'.bin2hex(random_bytes(4));
	}

	private function parseDateTime(string $value): \DateTimeImmutable
	{
		try {
			return new \DateTimeImmutable($value)->setTimezone(new \DateTimeZone('UTC'));
		} catch (\Throwable) {
			throw new BadRequestHttpException('Invalid ISO-8601 timestamp.');
		}
	}
}
