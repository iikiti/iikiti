<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Publishing;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Content\Revision\RevisionState;
use iikiti\CMS\Entity\Content\ContentPublishingState;
use iikiti\CMS\Entity\ContentRevision;
use iikiti\CMS\Entity\Object\ContentTypeDefinition;
use iikiti\CMS\Entity\Object\CustomContentEntry;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Entity\Workflow\WorkflowDefinition;
use iikiti\CMS\Entity\Workflow\WorkflowDefinitionVersion;
use iikiti\CMS\Entity\Workflow\WorkflowInstance;
use iikiti\CMS\Entity\Workflow\WorkflowInstanceEvent;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Content\ContentPublishingStateRepository;
use iikiti\CMS\Repository\ContentRevisionRepository;
use iikiti\CMS\Repository\Object\ContentTypeDefinitionRepository;
use iikiti\CMS\Workflow\Policy\WorkflowAccessPolicy;
use iikiti\CMS\Workflow\Runtime\WorkflowFormValidator;
use iikiti\CMS\Workflow\Runtime\WorkflowInstanceManager;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Primary API-first application service for editorial publishing workflows,
 * per-object workflow selection, scheduling, and direct-publish enforcement.
 */
final readonly class ContentPublishingManager
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private ContentWorkflowSubjectResolver $subjectResolver,
		private ContentPublishingStateRepository $states,
		private ContentPublishingStateSynchronizer $synchronizer,
		private ContentWorkflowPolicyResolver $policyResolver,
		private WorkflowInstanceManager $workflowInstances,
		private WorkflowFormValidator $formValidator,
		private WorkflowAccessPolicy $accessPolicy,
		private ContentPublishingTypeRegistry $types,
		private ?ContentRevisionRepository $revisions = null,
		private ?AuditRecorder $auditRecorder = null,
	) {
	}

	/** @return array<string,mixed> */
	public function getStatus(string $type, int $id, User $actor): array
	{
		$subject = $this->resolveAndAuthorize($type, $id, $actor, 'write');
		$state = $this->synchronizer->getOrCreateState($subject);
		$this->entityManager->flush();

		return $this->serializeStatus($subject, $state, $actor);
	}

	/** @return array<string,mixed> */
	public function selectWorkflow(string $type, int $id, int $workflowDefinitionId, User $actor): array
	{
		$subject = $this->resolveAndAuthorize($type, $id, $actor, 'write');
		$state = $this->synchronizer->getOrCreateState($subject);
		$resolved = $this->policyResolver->resolve($subject->getEffectiveSiteId(), $subject->objectType, $state);

		if (!$resolved['allowEditorSelection'] && !$this->accessPolicy->isGlobalAdmin($actor)) {
			throw new AccessDeniedHttpException('Workflow selection is locked by policy for this content type.');
		}

		// Prevent swapping workflows while an approval or schedule cycle is active.
		if (in_array($state->getLifecycleState(), ['in_review', 'approved', 'scheduled'], true)) {
			throw new ConflictHttpException('Cannot change workflow while content is in review, approved, or scheduled.');
		}

		$selected = null;
		foreach ($resolved['allowedDefinitions'] as $candidate) {
			if ((int) $candidate->getId() === $workflowDefinitionId) {
				$selected = $candidate;
				break;
			}
		}
		if (!$selected instanceof WorkflowDefinition) {
			throw new BadRequestHttpException('Selected workflow is not allowed for this content target.');
		}

		$activeInstance = $state->getActiveWorkflowInstance();
		if ($activeInstance instanceof WorkflowInstance && 'active' === $activeInstance->getExecutionState()) {
			$this->workflowInstances->terminateInstance($activeInstance, $actor, 'Switched content publishing workflow.');
		}

		$state->setWorkflowDefinition($selected);
		$state->setActiveWorkflowInstance(null);
		$this->entityManager->flush();

		$this->ensureActiveInstance($subject, $state, $actor, $selected);
		$this->entityManager->flush();

		$this->auditRecorder?->record(
			summary: sprintf('Selected workflow "%s" for %s #%d', $selected->getKey(), $subject->objectType, $subject->objectId),
			action: 'updated_configuration',
			objectType: $subject->typeDefinition->permissionObjectType,
			objectId: $subject->objectId,
			details: ['workflowKey' => $selected->getKey()],
		);

		return $this->serializeStatus($subject, $state, $actor);
	}

	/**
	 * @param array<string,mixed> $payload
	 *
	 * @return array<string,mixed>
	 */
	public function applyTransition(string $type, int $id, string $transitionName, array $payload, User $actor): array
	{
		$requiredAction = in_array($transitionName, ['approve', 'publish_now', 'schedule', 'unpublish', 'archive', 'archive_draft'], true) ?
			'publish' :
			'write';
		$subject = $this->resolveAndAuthorize($type, $id, $actor, $requiredAction);
		$state = $this->synchronizer->getOrCreateState($subject);
		$this->entityManager->flush();

		$instance = $this->ensureActiveInstance($subject, $state, $actor);
		$formData = is_array($payload['data'] ?? null) ? $payload['data'] : [];
		$validatedData = $this->formValidator->validateTransitionData($instance, $transitionName, $formData);

		$context = $validatedData;
		foreach (['publishAt' => 'publish_at', 'unpublishAt' => 'unpublish_at', 'note' => 'note'] as $inputKey => $ctxKey) {
			if (isset($payload[$inputKey]) && is_scalar($payload[$inputKey])) {
				$context[$ctxKey] = (string) $payload[$inputKey];
			}
		}

		$this->workflowInstances->applyTransition($instance, $transitionName, $actor, $context);
		$freshState = $this->states->findByObjectId($subject->objectId) ?? $state;

		return $this->serializeStatus($subject, $freshState, $actor);
	}

	/**
	 * @return array<string,mixed>
	 */
	public function schedule(string $type, int $id, string $publishAt, ?string $unpublishAt, User $actor): array
	{
		$subject = $this->resolveAndAuthorize($type, $id, $actor, 'publish');
		$state = $this->synchronizer->getOrCreateState($subject);
		$this->entityManager->flush();

		$instance = $this->ensureActiveInstance($subject, $state, $actor);
		$enabled = $this->workflowInstances->getEnabledTransitions($instance, $actor);
		if (in_array('schedule', $enabled, true)) {
			return $this->applyTransition($type, $id, 'schedule', ['publishAt' => $publishAt, 'unpublishAt' => $unpublishAt], $actor);
		}

		// Allow updating unpublishAt directly when already published.
		if ($state->isLive() && null !== $unpublishAt && '' !== trim($unpublishAt)) {
			if (!$subject->typeDefinition->supportsUnpublish) {
				throw new BadRequestHttpException(sprintf('Content type "%s" does not support unpublish_at.', $subject->objectType));
			}
			$parsed = new \DateTimeImmutable($unpublishAt);
			if ($parsed <= new \DateTimeImmutable('now', new \DateTimeZone('UTC'))) {
				throw new BadRequestHttpException('unpublish_at must be in the future.');
			}
			$state->setUnpublishAt($parsed->setTimezone(new \DateTimeZone('UTC')));
			$this->synchronizer->syncProjection($subject, $state);
			$this->entityManager->flush();

			return $this->serializeStatus($subject, $state, $actor);
		}

		throw new ConflictHttpException('Content must be approved before scheduling.');
	}

	/** @return array<string,mixed> */
	public function cancelSchedule(string $type, int $id, User $actor): array
	{
		$subject = $this->resolveAndAuthorize($type, $id, $actor, 'write');
		$state = $this->synchronizer->getOrCreateState($subject);
		$this->entityManager->flush();

		$instance = $this->ensureActiveInstance($subject, $state, $actor);
		$enabled = $this->workflowInstances->getEnabledTransitions($instance, $actor);
		if (in_array('cancel_schedule', $enabled, true)) {
			return $this->applyTransition($type, $id, 'cancel_schedule', [], $actor);
		}

		$state->setPublishAt(null);
		$state->setUnpublishAt(null);
		$state->setScheduledRevisionNumber(null);
		$this->synchronizer->syncProjection($subject, $state);
		$this->entityManager->flush();

		return $this->serializeStatus($subject, $state, $actor);
	}

	/** @return array<string,mixed> */
	public function reopenArchived(string $type, int $id, User $actor): array
	{
		$subject = $this->resolveAndAuthorize($type, $id, $actor, 'publish');
		$state = $this->synchronizer->getOrCreateState($subject);
		if ('archived' !== $state->getLifecycleState()) {
			throw new ConflictHttpException('Only archived content can be reopened.');
		}

		$state->setActiveWorkflowInstance(null);
		$state->setLifecycleState('draft');
		$state->setIsLive(false);
		$this->synchronizer->syncProjection($subject, $state);
		$this->entityManager->flush();

		$this->ensureActiveInstance($subject, $state, $actor);
		$this->entityManager->flush();

		return $this->serializeStatus($subject, $state, $actor);
	}

	/**
	 * Harmonized entry point for direct publish requests (`EditorStateController`,
	 * `RevisionManager::restore(publish: true)`, `SearchReplaceTargetApplier`).
	 *
	 * @return array{ok:bool, workflowRequired?:bool, error?:string, status?:int, publishingState:array<string,mixed>}
	 */
	public function requestPublish(string $type, int $id, User $actor, ?string $contentLocale = null): array
	{
		$subject = $this->resolveAndAuthorize($type, $id, $actor, 'write');
		if (!$this->isPublishableCustomEntry($subject)) {
			return [
				'ok' => false,
				'status' => 400,
				'error' => 'This content type does not support publishing.',
				'publishingState' => [],
			];
		}
		if (!$this->subjectResolver->authorizeActor($actor, $subject, 'publish')) {
			throw new AccessDeniedHttpException('You do not have permission to perform this publishing action.');
		}
		$state = $this->synchronizer->getOrCreateState($subject);
		$this->entityManager->flush();

		$instance = $this->ensureActiveInstance($subject, $state, $actor);
		$enabled = array_column($this->workflowInstances->getEnabledTransitionMetadata($instance, $actor, $subject), 'name');
		if (in_array('publish_now', $enabled, true)) {
			$context = null !== $contentLocale && '' !== $contentLocale ? ['content_locale' => $contentLocale] : [];
			$this->workflowInstances->applyTransition($instance, 'publish_now', $actor, $context);
			$fresh = $this->states->findByObjectId($subject->objectId) ?? $state;

			return [
				'ok' => true,
				'publishingState' => $this->serializeStatus($subject, $fresh, $actor),
			];
		}

		return [
			'ok' => false,
			'workflowRequired' => true,
			'status' => 409,
			'error' => 'Approval workflow required before publishing.',
			'publishingState' => $this->serializeStatus($subject, $state, $actor),
		];
	}

	/**
	 * Lazily ensures a workflow instance in `draft` when a published target receives
	 * new draft edits (keeping `is_live = true`).
	 */
	public function onDraftSaved(string $type, int $id, User $actor): void
	{
		$subject = $this->subjectResolver->resolve($this->types->normalizeTypeAlias($type).':'.$id);
		if (!$subject instanceof ContentWorkflowSubject) {
			return;
		}
		$state = $this->synchronizer->getOrCreateState($subject);
		$this->entityManager->flush();

		$instance = $this->ensureActiveInstance($subject, $state, $actor);
		if ('published' === $state->getLifecycleState()) {
			$enabled = $this->workflowInstances->getEnabledTransitions($instance, $actor);
			if (in_array('start_new_draft', $enabled, true)) {
				$this->workflowInstances->applyTransition($instance, 'start_new_draft', $actor);
			}
		}
	}

	/** @return list<array<string,mixed>> */
	public function listScheduled(User $actor, ?int $siteId = null, ?string $objectType = null, ?string $status = null, int $limit = 100): array
	{
		$qb = $this->states->createQueryBuilder('s')->
			orderBy('s.publishAt', 'ASC')->
			addOrderBy('s.updatedAt', 'DESC')->
			setMaxResults(max(1, min(500, $limit)));

		if (null !== $siteId) {
			$site = $this->entityManager->find(Site::class, $siteId);
			if (!$site instanceof Site || (!$this->accessPolicy->isGlobalAdmin($actor) && !$this->accessPolicy->canManageSite($actor, $site))) {
				throw new AccessDeniedHttpException('You cannot view scheduled content for this site.');
			}
			$qb->andWhere('s.siteId = :siteId')->setParameter('siteId', $siteId);
		} elseif (!$this->accessPolicy->isGlobalAdmin($actor)) {
			$currentSite = SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null;
			if (null === $currentSite || null === $currentSite->getId()) {
				throw new AccessDeniedHttpException('A site context is required.');
			}
			$qb->andWhere('s.siteId = :siteId')->setParameter('siteId', (int) $currentSite->getId());
		}

		if (null !== $objectType && '' !== trim($objectType)) {
			$qb->andWhere('s.objectType = :type')->setParameter('type', $this->types->normalizeTypeAlias($objectType));
		}

		if (null !== $status && '' !== trim($status)) {
			$qb->andWhere('s.lifecycleState = :status')->setParameter('status', trim($status));
		} else {
			$qb->andWhere('(s.publishAt IS NOT NULL OR s.unpublishAt IS NOT NULL OR s.lifecycleState IN (:activeStates))')->
				setParameter('activeStates', ['in_review', 'approved', 'scheduled']);
		}

		$items = [];
		foreach ($qb->getQuery()->getResult() as $row) {
			$items[] = [
				'objectId' => $row->getObjectId(),
				'objectType' => $row->getObjectType(),
				'siteId' => $row->getSiteId(),
				'lifecycleState' => $row->getLifecycleState(),
				'isLive' => $row->isLive(),
				'publishAt' => $row->getPublishAt()?->format(\DateTimeInterface::ATOM),
				'unpublishAt' => $row->getUnpublishAt()?->format(\DateTimeInterface::ATOM),
				'reviewRevisionNumber' => $row->getReviewRevisionNumber(),
				'scheduledRevisionNumber' => $row->getScheduledRevisionNumber(),
				'scheduleAttempts' => $row->getScheduleAttempts(),
				'scheduleLastError' => $row->getScheduleLastError(),
				'updatedAt' => $row->getUpdatedAt()->format(\DateTimeInterface::ATOM),
			];
		}

		return $items;
	}

	public function ensureActiveInstance(
		ContentWorkflowSubject $subject,
		ContentPublishingState $state,
		?User $actor,
		?WorkflowDefinition $overrideDefinition = null,
	): WorkflowInstance {
		$existing = $state->getActiveWorkflowInstance();
		if ($existing instanceof WorkflowInstance && 'active' === $existing->getExecutionState()) {
			return $existing;
		}

		$resolved = $this->policyResolver->resolve($subject->getEffectiveSiteId(), $subject->objectType, $state);
		$definition = $overrideDefinition ?? $resolved['activeDefinition'];
		$version = $this->entityManager->getRepository(WorkflowDefinitionVersion::class)->findOneBy([
			'definition' => $definition,
			'version' => $definition->getCurrentVersion(),
		]);
		if (!$version instanceof WorkflowDefinitionVersion) {
			throw new \LogicException('Workflow definition has no current version.');
		}

		$site = $subject->getEffectiveSiteId() > 0 ? $this->entityManager->find(Site::class, $subject->getEffectiveSiteId()) : null;
		$instance = $this->workflowInstances->start(
			$version,
			$site,
			ContentWorkflowSubjectResolver::KEY,
			$subject->objectType.':'.$subject->objectId,
			['objectType' => $subject->objectType, 'objectId' => $subject->objectId],
			$actor,
		);

		// If the target was already live (e.g. backfilled row without an instance), advance directly to published marking if needed.
		if ($state->isLive() && 'published' === $state->getLifecycleState() && !isset($instance->getMarking()['published'])) {
			$instance->setMarking(['published' => 1]);
		}

		$state->setActiveWorkflowInstance($instance);
		$this->entityManager->flush();

		return $instance;
	}

	/** @param 'read'|'write'|'publish' $action */
	private function resolveAndAuthorize(string $type, int $id, User $actor, string $action): ContentWorkflowSubject
	{
		$normalized = $this->types->normalizeTypeAlias($type);
		$subject = $this->subjectResolver->resolve($normalized.':'.$id);
		if (!$subject instanceof ContentWorkflowSubject) {
			throw new NotFoundHttpException('Content target not found.');
		}

		// Site-scope isolation check BEFORE PermissionChecker::canAccess().
		if (!$this->accessPolicy->isGlobalAdmin($actor)) {
			$currentSite = SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null;
			$targetSiteId = $subject->getEffectiveSiteId();
			if (0 !== $targetSiteId && (null === $currentSite || (int) $currentSite->getId() !== $targetSiteId)) {
				throw new NotFoundHttpException('Content target not found.');
			}
		}

		if (!$this->subjectResolver->authorizeActor($actor, $subject, $action)) {
			throw new AccessDeniedHttpException('You do not have permission to perform this publishing action.');
		}
		if ('publish' === $action && !$this->isPublishableCustomEntry($subject)) {
			throw new BadRequestHttpException('This content type does not support publishing.');
		}

		return $subject;
	}

	private function isPublishableCustomEntry(ContentWorkflowSubject $subject): bool
	{
		if (!$subject->object instanceof CustomContentEntry) {
			return true;
		}
		/** @var ContentTypeDefinitionRepository $repo */
		$repo = $this->entityManager->getRepository(ContentTypeDefinition::class);
		$slug = $subject->object->getContentTypeSlug();
		if ('' === $slug) {
			return false;
		}
		$ct = $repo->findBySlugForSite($slug, (int) $subject->object->getSiteId());

		return $ct instanceof ContentTypeDefinition && $ct->isPublishableType();
	}

	/** @return array<string,mixed> */
	private function serializeStatus(ContentWorkflowSubject $subject, ContentPublishingState $state, User $actor): array
	{
		$resolved = $this->policyResolver->resolve($subject->getEffectiveSiteId(), $subject->objectType, $state);
		$instance = $state->getActiveWorkflowInstance();
		$enabledTransitions = ($instance instanceof WorkflowInstance && 'active' === $instance->getExecutionState()) ?
			$this->workflowInstances->getEnabledTransitionMetadata($instance, $actor, $subject) :
			[];

		$draftDiverged = false;
		if (null !== $state->getReviewRevisionNumber() && null !== $subject->revisionTarget && null !== $this->revisions) {
			$reviewRev = $this->revisions->findOneByNumber($subject->object->getSiteId(), $subject->revisionTarget->type(), $subject->objectId, $state->getReviewRevisionNumber());
			if ($reviewRev instanceof ContentRevision) {
				$currentDraft = $subject->revisionTarget->snapshot($subject->object, RevisionState::Draft);
				$draftDiverged = $reviewRev->getContentHash() !== $currentDraft->hash();
			}
		}

		$events = [];
		if ($instance instanceof WorkflowInstance) {
			foreach ($this->entityManager->getRepository(WorkflowInstanceEvent::class)->findBy(['instance' => $instance], ['id' => 'DESC'], 20) as $ev) {
				$events[] = [
					'id' => $ev->getId(),
					'type' => $ev->getEventType(),
					'transition' => $ev->getTransitionName(),
					'fromMarking' => $ev->getFromMarking(),
					'toMarking' => $ev->getToMarking(),
					'details' => $ev->getDetails(),
				];
			}
		}

		return [
			'objectType' => $subject->objectType,
			'objectId' => $subject->objectId,
			'siteId' => $subject->getEffectiveSiteId(),
			'lifecycleState' => $state->getLifecycleState(),
			'isLive' => $state->isLive(),
			'supportsUnpublish' => $subject->typeDefinition->supportsUnpublish,
			'supportsPreview' => $subject->typeDefinition->supportsPreview,
			'publishAt' => $state->getPublishAt()?->format(\DateTimeInterface::ATOM),
			'unpublishAt' => $state->getUnpublishAt()?->format(\DateTimeInterface::ATOM),
			'publishedAt' => $state->getPublishedAt()?->format(\DateTimeInterface::ATOM),
			'reviewRevisionNumber' => $state->getReviewRevisionNumber(),
			'scheduledRevisionNumber' => $state->getScheduledRevisionNumber(),
			'lastPublishedRevisionNumber' => $state->getLastPublishedRevisionNumber(),
			'draftDivergedFromReview' => $draftDiverged,
			'activeWorkflow' => [
				'id' => $resolved['activeDefinition']->getId(),
				'key' => $resolved['activeDefinition']->getKey(),
				'name' => $resolved['activeDefinition']->getName(),
			],
			'allowEditorSelection' => $resolved['allowEditorSelection'] && !in_array($state->getLifecycleState(), ['in_review', 'approved', 'scheduled'], true),
			'allowedWorkflows' => array_map(static fn (WorkflowDefinition $d): array => [
				'id' => $d->getId(),
				'key' => $d->getKey(),
				'name' => $d->getName(),
			], $resolved['allowedDefinitions']),
			'instanceId' => $instance?->getId(),
			'marking' => $instance?->getMarking() ?? [],
			'enabledTransitions' => $enabledTransitions,
			'events' => $events,
		];
	}
}
