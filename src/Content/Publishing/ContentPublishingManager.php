<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Publishing;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Content\Revision\RevisionState;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\AbstractDigitalAsset;
use iikiti\CMS\Entity\Content\ContentPublishingState;
use iikiti\CMS\Entity\Content\ContentReleaseItem;
use iikiti\CMS\Entity\ContentRevision;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\ContentTypeDefinition;
use iikiti\CMS\Entity\Object\CustomContentEntry;
use iikiti\CMS\Entity\Object\Lexeme;
use iikiti\CMS\Entity\Object\Page;
use iikiti\CMS\Entity\Object\Shell;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\Template;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Entity\ObjectProperty;
use iikiti\CMS\Entity\Workflow\WorkflowDefinition;
use iikiti\CMS\Entity\Workflow\WorkflowDefinitionVersion;
use iikiti\CMS\Entity\Workflow\WorkflowInstance;
use iikiti\CMS\Entity\Workflow\WorkflowInstanceEvent;
use iikiti\CMS\Exception\DigitalAssetPublishBlockedException;
use iikiti\CMS\Profiler\ProfilerTimer;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Content\ContentPublishingStateRepository;
use iikiti\CMS\Repository\ContentRevisionRepository;
use iikiti\CMS\Repository\Object\ContentTypeDefinitionRepository;
use iikiti\CMS\Service\DigitalAssetAccessPolicy;
use iikiti\CMS\Workflow\Policy\WorkflowAccessPolicy;
use iikiti\CMS\Workflow\Runtime\WorkflowFormValidator;
use iikiti\CMS\Workflow\Runtime\WorkflowInstanceManager;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * Primary API-first application service for editorial publishing workflows,
 * per-object workflow selection, scheduling, and direct-publish enforcement.
 */
final readonly class ContentPublishingManager
{
	private const LOCALE_FILTER_FETCH_CAP = 1000;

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
		private ?ScheduledContentProcessor $scheduledProcessor = null,
		private ?DatabaseTableNameResolver $tableNames = null,
		private ?DigitalAssetAccessPolicy $assetAccessPolicy = null,
		private ?LoggerInterface $logger = null,
		private ?ProfilerTimer $profiler = null,
		private ?PrePublishCheckRunner $prePublishChecks = null,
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

	/** @return 'publish'|'write' */
	public function requiredPermissionForTransition(string $transitionName): string
	{
		return in_array($transitionName, ['approve', 'publish_now', 'publish_scheduled', 'schedule', 'reschedule', 'cancel_schedule', 'unpublish', 'unpublish_scheduled', 'archive', 'archive_draft'], true) ?
			'publish' :
			'write';
	}

	/** @param 'publish'|'read'|'write' $action */
	public function authorizeTarget(string $type, int $id, User $actor, string $action): ContentWorkflowSubject
	{
		return $this->resolveAndAuthorize($type, $id, $actor, $action);
	}

	/** @param list<array{objectType:string,objectId:int}> $items */
	public function validateBulkItems(array $items): void
	{
		$this->assertBulkItemsValid($items);
	}

	/**
	 * @param array<string,mixed> $payload
	 *
	 * @return array<string,mixed>
	 */
	public function applyTransition(string $type, int $id, string $transitionName, array $payload, User $actor): array
	{
		$requiredAction = $this->requiredPermissionForTransition($transitionName);
		$subject = $this->resolveAndAuthorize($type, $id, $actor, $requiredAction);
		$state = $this->synchronizer->getOrCreateState($subject);
		$this->entityManager->flush();

		$instance = $this->ensureActiveInstance($subject, $state, $actor);
		$formData = is_array($payload['data'] ?? null) ? $payload['data'] : [];
		$validatedData = $this->formValidator->validateTransitionData($instance, $transitionName, $formData);

		$context = $validatedData;
		foreach (['publishAt' => 'publish_at', 'note' => 'note', 'cancelTarget' => 'cancel_target'] as $inputKey => $ctxKey) {
			if (isset($payload[$inputKey]) && is_scalar($payload[$inputKey])) {
				$context[$ctxKey] = (string) $payload[$inputKey];
			}
		}
		if (array_key_exists('unpublishAt', $payload)) {
			$rawUnpublish = $payload['unpublishAt'];
			$context['unpublish_at'] = is_scalar($rawUnpublish) && '' !== trim((string) $rawUnpublish) ? trim((string) $rawUnpublish) : null;
		}

		$this->prePublishChecks?->assertPasses($subject->object, $instance->getSite(), $actor, $transitionName, $context);
		$this->workflowInstances->applyTransition($instance, $transitionName, $actor, $context);
		$freshState = $this->states->findByObjectId($subject->objectId) ?? $state;

		return $this->serializeStatus($subject, $freshState, $actor);
	}

	private const SYSTEM_ALLOWED_TRANSITIONS = ['submit_for_review', 'start_new_draft', 'return_to_draft'];

	/**
	 * Internal system transition path for verified non-user flows (e.g., directory
	 * content-intake submissions or signed owner-edit tokens). Callers must enforce
	 * their own domain verification and record explicit actorType: 'system' audit logs.
	 *
	 * @param array<string,mixed> $context
	 */
	public function applySystemTransition(string $type, int $id, string $transitionName, array $context = [], ?int $expectedSiteId = null): ContentPublishingState
	{
		if (!in_array($transitionName, self::SYSTEM_ALLOWED_TRANSITIONS, true)) {
			throw new BadRequestHttpException(sprintf('Transition "%s" is not permitted via system transition path.', $transitionName));
		}

		$normalized = $this->types->normalizeTypeAlias($type);
		$subject = $this->subjectResolver->resolve($normalized.':'.$id);
		if (!$subject instanceof ContentWorkflowSubject) {
			throw new NotFoundHttpException('Content target not found.');
		}
		if (null !== $expectedSiteId && $subject->getEffectiveSiteId() !== $expectedSiteId) {
			throw new NotFoundHttpException('Content target not found.');
		}
		if ($subject->object instanceof CustomContentEntry && !$this->isPublishableCustomEntry($subject)) {
			throw new BadRequestHttpException('This content type does not support publishing workflows.');
		}

		$state = $this->synchronizer->getOrCreateState($subject);
		$this->entityManager->flush();

		$instance = $this->ensureActiveInstance($subject, $state, null);
		$this->workflowInstances->applyTransition($instance, $transitionName, null, $context);

		return $this->states->findByObjectId($subject->objectId) ?? $state;
	}

	/**
	 * @return array<string,mixed>
	 */
	public function schedule(string $type, int $id, ?string $publishAt, ?string $unpublishAt, User $actor): array
	{
		$publishAt = null !== $publishAt && '' !== trim($publishAt) ? trim($publishAt) : null;
		$unpublishAt = null !== $unpublishAt && '' !== trim($unpublishAt) ? trim($unpublishAt) : null;
		if (null === $publishAt && null === $unpublishAt) {
			throw new BadRequestHttpException('At least one of publishAt or unpublishAt is required.');
		}

		$subject = $this->resolveAndAuthorize($type, $id, $actor, 'publish');
		$state = $this->synchronizer->getOrCreateState($subject);
		$this->entityManager->flush();

		$instance = $this->ensureActiveInstance($subject, $state, $actor);
		$enabled = $this->workflowInstances->getEnabledTransitions($instance, $actor);

		if (null !== $publishAt) {
			if (in_array('reschedule', $enabled, true)) {
				return $this->applyTransition($type, $id, 'reschedule', ['publishAt' => $publishAt, 'unpublishAt' => $unpublishAt], $actor);
			}
			if (in_array('schedule', $enabled, true)) {
				return $this->applyTransition($type, $id, 'schedule', ['publishAt' => $publishAt, 'unpublishAt' => $unpublishAt], $actor);
			}
			// Fallback for pre-migration v1 workflow instances already in `scheduled` state.
			if ('scheduled' === $state->getLifecycleState()) {
				$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
				$parsedPublish = $this->parseDateTime($publishAt, 'publishAt must be a valid ISO-8601 timestamp.');
				if ($parsedPublish < $now->modify('-60 seconds')) {
					throw new \InvalidArgumentException('publishAt must be in the future.');
				}
				$parsedUnpublish = null;
				if (null !== $unpublishAt) {
					if (!$subject->typeDefinition->supportsUnpublish) {
						throw new BadRequestHttpException(sprintf('Content type "%s" does not support unpublish_at.', $subject->objectType));
					}
					$parsedUnpublish = $this->parseDateTime($unpublishAt, 'unpublishAt must be a valid ISO-8601 timestamp.');
					if ($parsedUnpublish <= $parsedPublish) {
						throw new \InvalidArgumentException('unpublish_at must be strictly after publish_at.');
					}
				}
				$state->setPublishAt($parsedPublish);
				$state->setUnpublishAt($parsedUnpublish);
				$state->setScheduledByUserId($actor->getId());
				$state->clearScheduleErrors();
				$this->syncInstanceScheduleContext($instance, $state);
				$this->synchronizer->syncProjection($subject, $state);
				$this->entityManager->flush();

				$this->auditRecorder?->record(
					summary: sprintf('Rescheduled %s #%d', $subject->objectType, $subject->objectId),
					action: 'updated_configuration',
					objectType: $subject->typeDefinition->permissionObjectType,
					objectId: $subject->objectId,
					details: ['publishAt' => $parsedPublish->format(\DateTimeInterface::ATOM), 'unpublishAt' => $parsedUnpublish?->format(\DateTimeInterface::ATOM)],
				);

				return $this->serializeStatus($subject, $state, $actor);
			}

			throw new ConflictHttpException('Content must be approved before scheduling.');
		}

		// Standalone unpublishAt on already-live content.
		if ($state->isLive()) {
			if (!$subject->typeDefinition->supportsUnpublish) {
				throw new BadRequestHttpException(sprintf('Content type "%s" does not support unpublish_at.', $subject->objectType));
			}
			$parsed = $this->parseDateTime($unpublishAt, 'unpublishAt must be a valid ISO-8601 timestamp.');
			if ($parsed <= new \DateTimeImmutable('now', new \DateTimeZone('UTC'))) {
				throw new \InvalidArgumentException('unpublish_at must be in the future.');
			}
			$state->setUnpublishAt($parsed);
			$state->clearScheduleErrors();
			$this->syncInstanceScheduleContext($instance, $state);
			$this->synchronizer->syncProjection($subject, $state);
			$this->entityManager->flush();

			$this->auditRecorder?->record(
				summary: sprintf('Scheduled unpublish for %s #%d', $subject->objectType, $subject->objectId),
				action: 'updated_configuration',
				objectType: $subject->typeDefinition->permissionObjectType,
				objectId: $subject->objectId,
				details: ['unpublishAt' => $parsed->format(\DateTimeInterface::ATOM)],
			);

			return $this->serializeStatus($subject, $state, $actor);
		}

		throw new ConflictHttpException('Only live content can set a standalone unpublish_at timestamp.');
	}

	/** @return array<string,mixed> */
	public function cancelSchedule(string $type, int $id, User $actor, string $target = 'all'): array
	{
		if (!in_array($target, ['all', 'publish', 'unpublish'], true)) {
			throw new BadRequestHttpException('target must be one of: all, publish, unpublish.');
		}

		$subject = $this->resolveAndAuthorize($type, $id, $actor, 'publish');
		$state = $this->synchronizer->getOrCreateState($subject);
		$this->entityManager->flush();

		$instance = $this->ensureActiveInstance($subject, $state, $actor);
		if ('unpublish' === $target) {
			$state->setUnpublishAt(null);
			if (null === $state->getPublishAt()) {
				$state->clearScheduleErrors();
			}
			$this->syncInstanceScheduleContext($instance, $state);
			$this->synchronizer->syncProjection($subject, $state);
			$this->entityManager->flush();

			$this->auditRecorder?->record(
				summary: sprintf('Cleared scheduled unpublish for %s #%d', $subject->objectType, $subject->objectId),
				action: 'updated_configuration',
				objectType: $subject->typeDefinition->permissionObjectType,
				objectId: $subject->objectId,
				details: ['target' => 'unpublish'],
			);

			return $this->serializeStatus($subject, $state, $actor);
		}

		$enabled = $this->workflowInstances->getEnabledTransitions($instance, $actor);
		if (in_array('cancel_schedule', $enabled, true)) {
			return $this->applyTransition($type, $id, 'cancel_schedule', ['cancelTarget' => $target], $actor);
		}
		if ('scheduled' === $state->getLifecycleState()) {
			throw new ConflictHttpException('Cannot cancel schedule in the current workflow state.');
		}

		$state->setPublishAt(null);
		$state->setScheduledRevisionNumber(null);
		if ('all' === $target || !$state->isLive()) {
			$state->setUnpublishAt(null);
		}
		$state->clearScheduleErrors();
		$this->syncInstanceScheduleContext($instance, $state);
		$this->synchronizer->syncProjection($subject, $state);
		$this->entityManager->flush();

		$this->auditRecorder?->record(
			summary: sprintf('Cleared schedule for %s #%d', $subject->objectType, $subject->objectId),
			action: 'updated_configuration',
			objectType: $subject->typeDefinition->permissionObjectType,
			objectId: $subject->objectId,
			details: ['target' => $target],
		);

		return $this->serializeStatus($subject, $state, $actor);
	}

	/** @return array<string,mixed> */
	public function retrySchedule(string $type, int $id, bool $runNow, User $actor): array
	{
		$subject = $this->resolveAndAuthorize($type, $id, $actor, 'publish');
		$state = $this->synchronizer->getOrCreateState($subject);
		$state->clearScheduleErrors();
		$this->entityManager->flush();

		$this->auditRecorder?->record(
			summary: sprintf('Reset schedule retry state for %s #%d', $subject->objectType, $subject->objectId),
			action: 'updated_configuration',
			objectType: $subject->typeDefinition->permissionObjectType,
			objectId: $subject->objectId,
			details: ['runNow' => $runNow],
		);

		if ($runNow && null !== $this->scheduledProcessor) {
			$actorId = $actor->getId();
			$this->scheduledProcessor->processSingle($subject->objectId, $subject->objectType);
			$actor = $this->ensureManagedActor($actor, $actorId);
			if (!$this->entityManager->contains($subject->object)) {
				$reloadedSubject = $this->subjectResolver->resolve($subject->objectType.':'.$subject->objectId);
				if ($reloadedSubject instanceof ContentWorkflowSubject) {
					$subject = $reloadedSubject;
				}
			}
		}

		$fresh = $this->states->findByObjectId($subject->objectId) ?? $state;
		$this->entityManager->refresh($fresh);

		return $this->serializeStatus($subject, $fresh, $actor);
	}

	/**
	 * @param list<array{objectType:string,objectId:int}> $items
	 *
	 * @return array{succeeded:list<array<string,mixed>>, failed:list<array{objectType:string,objectId:int,error:string,status:int}>, summary:array{total:int,succeeded:int,failed:int}}
	 */
	public function bulkSchedule(array $items, ?string $publishAt, ?string $unpublishAt, User $actor): array
	{
		$this->assertBulkItemsValid($items);
		$actorId = $actor->getId();
		$succeeded = [];
		$failed = [];

		foreach ($items as $item) {
			$actor = $this->ensureManagedActor($actor, $actorId);
			try {
				$succeeded[] = $this->schedule($item['objectType'], $item['objectId'], $publishAt, $unpublishAt, $actor);
			} catch (\Throwable $e) {
				$failed[] = [
					'objectType' => $item['objectType'],
					'objectId' => $item['objectId'],
					'error' => $this->sanitizeBulkError($e, $item['objectType'], $item['objectId']),
					'status' => $this->httpStatusForThrowable($e),
				];
			}
		}

		return [
			'succeeded' => $succeeded,
			'failed' => $failed,
			'summary' => [
				'total' => count($items),
				'succeeded' => count($succeeded),
				'failed' => count($failed),
			],
		];
	}

	/**
	 * @param list<array{objectType:string,objectId:int}> $items
	 *
	 * @return array{succeeded:list<array<string,mixed>>, failed:list<array{objectType:string,objectId:int,error:string,status:int}>, summary:array{total:int,succeeded:int,failed:int}}
	 */
	public function bulkCancelSchedule(array $items, string $target, User $actor): array
	{
		$this->assertBulkItemsValid($items);
		$actorId = $actor->getId();
		$succeeded = [];
		$failed = [];

		foreach ($items as $item) {
			$actor = $this->ensureManagedActor($actor, $actorId);
			try {
				$succeeded[] = $this->cancelSchedule($item['objectType'], $item['objectId'], $actor, $target);
			} catch (\Throwable $e) {
				$failed[] = [
					'objectType' => $item['objectType'],
					'objectId' => $item['objectId'],
					'error' => $this->sanitizeBulkError($e, $item['objectType'], $item['objectId']),
					'status' => $this->httpStatusForThrowable($e),
				];
			}
		}

		return [
			'succeeded' => $succeeded,
			'failed' => $failed,
			'summary' => [
				'total' => count($items),
				'succeeded' => count($succeeded),
				'failed' => count($failed),
			],
		];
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
			$this->prePublishChecks?->assertPasses($subject->object, $instance->getSite(), $actor, 'publish_now', $context);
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

	/** @return array{items:list<array<string,mixed>>, total:int, filters:array<string,mixed>} */
	public function listScheduled(
		User $actor,
		?int $siteId = null,
		?string $objectType = null,
		?string $status = null,
		?bool $halted = null,
		?string $search = null,
		int $limit = 100,
		?ScheduledListCriteria $criteria = null,
	): array {
		$boundedLimit = max(1, min(200, $limit));
		$qb = $this->states->createQueryBuilder('s')->
			orderBy('s.publishAt', \SortDirection::Ascending)->
			addOrderBy('s.updatedAt', \SortDirection::Descending)->
			setMaxResults($boundedLimit);

		$effectiveSiteId = $siteId;
		$isGlobalAdmin = $this->accessPolicy->isGlobalAdmin($actor);
		if (null !== $effectiveSiteId) {
			$site = $this->entityManager->find(Site::class, $effectiveSiteId);
			if (!$site instanceof Site || (!$isGlobalAdmin && !$this->accessPolicy->canManageSite($actor, $site))) {
				throw new AccessDeniedHttpException('You cannot view scheduled content for this site.');
			}
		} elseif (!$isGlobalAdmin) {
			$currentSite = SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null;
			if (null === $currentSite || null === $currentSite->getId() || !$this->accessPolicy->canManageSite($actor, $currentSite)) {
				throw new AccessDeniedHttpException('A site context is required.');
			}
			$effectiveSiteId = (int) $currentSite->getId();
		}

		if (null !== $effectiveSiteId) {
			// Non-asset rows are scoped by s.siteId; digital_asset rows are scoped strictly by digital_asset_site_grants
			// (and for non-global-admins, only assets whose entire grant set is manageable by the actor).
			$grantsTable = null !== $this->tableNames ?
				$this->tableNames->resolve('digital_asset_site_grants') :
				'digital_asset_site_grants';
			$connection = $this->entityManager->getConnection();

			if ($isGlobalAdmin) {
				$grantedAssetIds = array_map(
					static fn (mixed $id): int => (int) $id,
					$connection->fetchFirstColumn(
						sprintf('SELECT asset_id FROM %s WHERE site_id = :siteId', $grantsTable),
						['siteId' => $effectiveSiteId],
					),
				);
			} else {
				$manageableIds = array_map('intval', $this->assetAccessPolicy?->getManageableSiteIds($actor) ?? []);
				if (!in_array($effectiveSiteId, $manageableIds, true)) {
					$grantedAssetIds = [];
				} else {
					$grantedAssetIds = array_map(
						static fn (mixed $id): int => (int) $id,
						$connection->fetchFirstColumn(
							sprintf(
								'SELECT g.asset_id FROM %s g WHERE g.site_id = :siteId '.
								'AND NOT EXISTS (SELECT 1 FROM %s g2 WHERE g2.asset_id = g.asset_id AND g2.site_id NOT IN (:manageableIds))',
								$grantsTable,
								$grantsTable,
							),
							['siteId' => $effectiveSiteId, 'manageableIds' => $manageableIds],
							['manageableIds' => ArrayParameterType::INTEGER],
						),
					);
				}
			}

			if ([] !== $grantedAssetIds) {
				$qb->andWhere("(s.objectType <> 'digital_asset' AND s.siteId = :siteId) OR (s.objectType = 'digital_asset' AND s.objectId IN (:grantedAssetIds))")->
					setParameter('siteId', $effectiveSiteId)->
					setParameter('grantedAssetIds', $grantedAssetIds);
			} else {
				$qb->andWhere("s.objectType <> 'digital_asset' AND s.siteId = :siteId")->
					setParameter('siteId', $effectiveSiteId);
			}
		}

		$normalizedType = null !== $objectType && '' !== trim($objectType) ? $this->types->normalizeTypeAlias($objectType) : null;
		if (null !== $normalizedType) {
			$qb->andWhere('s.objectType = :type')->setParameter('type', $normalizedType);
		}

		$normalizedStatus = null !== $status && '' !== trim($status) ? trim($status) : null;
		if ('pending_unpublish' === $normalizedStatus) {
			$qb->andWhere('s.isLive = true AND s.unpublishAt IS NOT NULL');
		} elseif (null !== $normalizedStatus) {
			$qb->andWhere('s.lifecycleState = :status')->setParameter('status', $normalizedStatus);
		} else {
			$qb->andWhere('(s.publishAt IS NOT NULL OR s.unpublishAt IS NOT NULL OR s.lifecycleState IN (:activeStates))')->
				setParameter('activeStates', ['in_review', 'approved', 'scheduled']);
		}

		if (true === $halted) {
			$qb->andWhere('s.scheduleAttempts >= 5');
		} elseif (false === $halted) {
			$qb->andWhere('s.scheduleAttempts < 5');
		}

		if (null !== $criteria && !$criteria->isEmpty()) {
			$this->applyScheduledCriteria($qb, $criteria, $effectiveSiteId);
			if (null !== $criteria->locale) {
				// Locale lives in an object property, so it is filtered after loading; over-fetch so the limit stays meaningful.
				$qb->setMaxResults(self::LOCALE_FILTER_FETCH_CAP);
			}
		}

		$runQuery = static fn (): array => $qb->getQuery()->getResult();
		/** @var list<ContentPublishingState> $rows */
		$rows = null !== $this->profiler ?
			$this->profiler->measure('iikiti.publishing.list_scheduled', $runQuery, 'publishing') :
			$runQuery();
		$metadataByTarget = $this->loadTargetMetadata($rows);
		$releaseIdsByTarget = $this->loadReleaseIdsByTarget($rows);
		$localeNeedle = null !== $criteria?->locale ? mb_strtolower($criteria->locale) : null;
		$searchNeedle = null !== $search && '' !== trim($search) ? mb_strtolower(trim($search)) : null;

		$items = [];
		foreach ($rows as $row) {
			$key = $row->getObjectType().':'.$row->getObjectId();
			$meta = $metadataByTarget[$key] ?? ['title' => null, 'editorUrl' => null, 'locales' => [], 'defaultLocale' => null, 'contentTypeSlug' => null];
			if (null !== $localeNeedle && !in_array($localeNeedle, $meta['locales'], true)) {
				continue;
			}
			if (count($items) >= $boundedLimit) {
				break;
			}
			if (null !== $searchNeedle) {
				$haystack = mb_strtolower(sprintf('%s %s %d', $meta['title'] ?? '', $row->getObjectType(), $row->getObjectId()));
				if (!str_contains($haystack, $searchNeedle)) {
					continue;
				}
			}

			$typeDef = $this->types->get($row->getObjectType());
			$supportsUnpublish = null !== $typeDef ? $typeDef->supportsUnpublish : true;
			$items[] = [
				'objectId' => $row->getObjectId(),
				'objectType' => $row->getObjectType(),
				'siteId' => $row->getSiteId(),
				'title' => $meta['title'],
				'editorUrl' => $meta['editorUrl'],
				'locale' => $meta['defaultLocale'],
				'contentTypeSlug' => $meta['contentTypeSlug'],
				'releaseIds' => $releaseIdsByTarget[$key] ?? [],
				'lifecycleState' => $row->getLifecycleState(),
				'isLive' => $row->isLive(),
				'supportsUnpublish' => $supportsUnpublish,
				'publishAt' => $row->getPublishAt()?->format(\DateTimeInterface::ATOM),
				'unpublishAt' => $row->getUnpublishAt()?->format(\DateTimeInterface::ATOM),
				'reviewRevisionNumber' => $row->getReviewRevisionNumber(),
				'scheduledRevisionNumber' => $row->getScheduledRevisionNumber(),
				'scheduleAttempts' => $row->getScheduleAttempts(),
				'scheduleLastError' => $row->getScheduleLastError(),
				'scheduleNextRetryAt' => $row->getScheduleNextRetryAt()?->format(\DateTimeInterface::ATOM),
				'isHalted' => $row->getScheduleAttempts() >= 5,
				'updatedAt' => $row->getUpdatedAt()->format(\DateTimeInterface::ATOM),
			];
		}

		return [
			'items' => $items,
			'total' => count($items),
			'filters' => [
				'siteId' => $effectiveSiteId,
				'objectType' => $normalizedType,
				'status' => $normalizedStatus,
				'halted' => $halted,
				'search' => $searchNeedle,
				'from' => $criteria?->from?->format(\DateTimeInterface::ATOM),
				'to' => $criteria?->to?->format(\DateTimeInterface::ATOM),
				'contentTypeSlug' => $criteria?->contentTypeSlug,
				'locale' => $criteria?->locale,
				'releaseId' => $criteria?->releaseId,
				'limit' => $boundedLimit,
			],
		];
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

		$site = ($subject->object instanceof AbstractDigitalAsset || $subject->getEffectiveSiteId() <= 0) ?
			null :
			$this->entityManager->find(Site::class, $subject->getEffectiveSiteId());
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
			if ($subject->object instanceof AbstractDigitalAsset) {
				if (!$currentSite instanceof Site || !$this->subjectResolver->isAllowedInSite($subject, $currentSite)) {
					throw new NotFoundHttpException('Content target not found.');
				}
			} else {
				$targetSiteId = $subject->getEffectiveSiteId();
				if (0 !== $targetSiteId && (null === $currentSite || (int) $currentSite->getId() !== $targetSiteId)) {
					throw new NotFoundHttpException('Content target not found.');
				}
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
			'scheduleAttempts' => $state->getScheduleAttempts(),
			'scheduleLastError' => $state->getScheduleLastError(),
			'scheduleNextRetryAt' => $state->getScheduleNextRetryAt()?->format(\DateTimeInterface::ATOM),
			'isHalted' => $state->getScheduleAttempts() >= 5,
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

	/** @param list<array<string,mixed>> $items */
	private function assertBulkItemsValid(array $items): void
	{
		if ([] === $items || count($items) > 100) {
			throw new BadRequestHttpException('items must contain between 1 and 100 entries.');
		}
		foreach ($items as $item) {
			$rawType = $item['objectType'] ?? null;
			$rawId = $item['objectId'] ?? null;
			if (!is_string($rawType) || '' === trim($rawType) || !is_int($rawId) || $rawId < 1) {
				throw new BadRequestHttpException('Each item must specify a non-empty objectType and positive integer objectId.');
			}
		}
	}

	private function ensureManagedActor(User $actor, int|string|null $actorId): User
	{
		if ($this->entityManager->contains($actor) || null === $actorId) {
			return $actor;
		}
		$reloaded = $this->entityManager->find(User::class, $actorId);
		if (!$reloaded instanceof User) {
			throw new AccessDeniedHttpException('Acting user could not be reloaded.');
		}

		return $reloaded;
	}

	private function syncInstanceScheduleContext(?WorkflowInstance $instance, ContentPublishingState $state): void
	{
		if (!$instance instanceof WorkflowInstance) {
			return;
		}
		$ctx = $instance->getContext();
		$ctx['publish_at'] = $state->getPublishAt()?->format(\DateTimeInterface::ATOM);
		$ctx['unpublish_at'] = $state->getUnpublishAt()?->format(\DateTimeInterface::ATOM);
		$instance->setContext($ctx);
	}

	private function sanitizeBulkError(\Throwable $exception, string $objectType, int $objectId): string
	{
		if (
			$exception instanceof NotFoundHttpException ||
			$exception instanceof AccessDeniedHttpException ||
			$exception instanceof BadRequestHttpException ||
			$exception instanceof ConflictHttpException ||
			$exception instanceof UnprocessableEntityHttpException ||
			$exception instanceof DigitalAssetPublishBlockedException ||
			$exception instanceof \LogicException
		) {
			return $exception->getMessage();
		}

		$this->logger?->error('Unexpected bulk scheduling error.', [
			'objectType' => $objectType,
			'objectId' => $objectId,
			'exception' => $exception,
		]);

		return 'An unexpected error occurred.';
	}

	private function httpStatusForThrowable(\Throwable $exception): int
	{
		return match (true) {
			$exception instanceof NotFoundHttpException => 404,
			$exception instanceof AccessDeniedHttpException => 403,
			$exception instanceof BadRequestHttpException => 400,
			$exception instanceof UnprocessableEntityHttpException,
			$exception instanceof DigitalAssetPublishBlockedException,
			$exception instanceof \InvalidArgumentException => 422,
			$exception instanceof ConflictHttpException, $exception instanceof \LogicException => 409,
			default => 500,
		};
	}

	private function parseDateTime(string $value, string $errorMessage): \DateTimeImmutable
	{
		try {
			return new \DateTimeImmutable($value)->setTimezone(new \DateTimeZone('UTC'));
		} catch (\Throwable) {
			throw new \InvalidArgumentException($errorMessage);
		}
	}

	/**
	 * Batch-load titles and editor/admin URLs grouped by objectType (no N+1 queries).
	 *
	 * @param list<ContentPublishingState> $rows
	 *
	 * @return array<string, array{title:?string, editorUrl:?string, locales:list<string>, defaultLocale:?string, contentTypeSlug:?string}>
	 */
	private function loadTargetMetadata(array $rows): array
	{
		$idsByType = [];
		foreach ($rows as $row) {
			$idsByType[$row->getObjectType()][] = $row->getObjectId();
		}

		$allIds = [];
		foreach ($idsByType as $ids) {
			foreach ($ids as $id) {
				$allIds[$id] = $id;
			}
		}
		$localeSettingsByObjectId = $this->loadLocaleSettingsByObjectId(array_values($allIds));

		$result = [];
		foreach ($idsByType as $objectType => $ids) {
			$typeDef = $this->types->get($objectType);
			$entityClass = (null !== $typeDef && null !== $typeDef->entityClass) ? $typeDef->entityClass : DbObject::class;
			$repo = $this->entityManager->getRepository($entityClass);
			$uniqueIds = array_values(array_unique($ids));
			$entities = $repo->findBy(['id' => $uniqueIds], null, null, null, ['filterBySite' => false, 'filterByPublished' => false, 'cache' => false]);

			foreach ($entities as $entity) {
				if (null === $entity->getId()) {
					continue;
				}
				$id = (int) $entity->getId();
				$result[$objectType.':'.$id] = $this->extractTitleAndUrl($objectType, $id, $entity) + $this->extractCalendarMetadata($entity, $localeSettingsByObjectId[$id] ?? null);
			}
		}

		return $result;
	}

	/**
	 * Batch-loads `locale_settings` ObjectProperty values in one query to avoid N+1 lazy property loads.
	 *
	 * @param list<int> $objectIds
	 *
	 * @return array<int,mixed>
	 */
	private function loadLocaleSettingsByObjectId(array $objectIds): array
	{
		if ([] === $objectIds) {
			return [];
		}
		$rows = $this->entityManager->createQueryBuilder()->
			select('IDENTITY(p.object) AS objectId, p.value AS value')->
			from(ObjectProperty::class, 'p')->
			where('p.name = :propName AND p.object IN (:ids)')->
			setParameter('propName', 'locale_settings')->
			setParameter('ids', $objectIds)->
			getQuery()->
			getArrayResult();

		$map = [];
		foreach ($rows as $row) {
			$map[(int) $row['objectId']] = $row['value'] ?? null;
		}

		return $map;
	}

	/**
	 * Locale match set = the object's default content locale plus its supported content locales (lower-cased).
	 * Objects that inherit locale settings from the site expose none, so they only match an unfiltered query.
	 *
	 * @return array{locales:list<string>, defaultLocale:?string, contentTypeSlug:?string}
	 */
	private function extractCalendarMetadata(DbObject $entity, mixed $rawLocaleSettings = null): array
	{
		$default = null;
		$locales = [];
		if (is_array($rawLocaleSettings)) {
			$config = is_array($rawLocaleSettings['locales'] ?? null) ? $rawLocaleSettings['locales'] : $rawLocaleSettings;
			if (is_string($config['default'] ?? null)) {
				$parsed = \iikiti\CMS\Value\LocaleTag::tryFromString($config['default']);
				if (null !== $parsed) {
					$default = $parsed->getTag();
					$locales[] = mb_strtolower($default);
				}
			}
			if (is_array($config['content'] ?? null)) {
				foreach ($config['content'] as $rawTag) {
					if (is_string($rawTag)) {
						$parsed = \iikiti\CMS\Value\LocaleTag::tryFromString($rawTag);
						if (null !== $parsed) {
							$locales[] = mb_strtolower($parsed->getTag());
						}
					}
				}
			}
		}

		return [
			'locales' => array_values(array_unique($locales)),
			'defaultLocale' => $default,
			'contentTypeSlug' => $entity instanceof CustomContentEntry ? $entity->getContentTypeSlug() : null,
		];
	}

	/**
	 * Date range, content type and release-bundle filters. Release items are always matched on the
	 * state row's own site so another site's bundle can never surface items here.
	 */
	private function applyScheduledCriteria(\Doctrine\ORM\QueryBuilder $qb, ScheduledListCriteria $criteria, ?int $effectiveSiteId): void
	{
		if (null !== $criteria->from && null !== $criteria->to) {
			$qb->andWhere('((s.publishAt >= :rangeFrom AND s.publishAt <= :rangeTo) OR (s.unpublishAt >= :rangeFrom AND s.unpublishAt <= :rangeTo))')->
				setParameter('rangeFrom', $criteria->from)->
				setParameter('rangeTo', $criteria->to);
		} elseif (null !== $criteria->from) {
			$qb->andWhere('(s.publishAt >= :rangeFrom OR s.unpublishAt >= :rangeFrom)')->setParameter('rangeFrom', $criteria->from);
		} elseif (null !== $criteria->to) {
			$qb->andWhere('(s.publishAt <= :rangeTo OR s.unpublishAt <= :rangeTo)')->setParameter('rangeTo', $criteria->to);
		}
		if (null !== $criteria->contentTypeSlug) {
			$qb->andWhere("s.objectType = 'customcontententry' AND s.objectId IN (SELECT cce.id FROM ".CustomContentEntry::class.' cce WHERE cce.contentTypeSlug = :contentTypeSlug)')->
				setParameter('contentTypeSlug', $criteria->contentTypeSlug);
		}
		if (null !== $criteria->releaseId) {
			if (null === $effectiveSiteId) {
				throw new BadRequestHttpException('A siteId is required when filtering by release bundle.');
			}
			$qb->andWhere('EXISTS (SELECT 1 FROM '.ContentReleaseItem::class.' cri WHERE cri.releaseId = :releaseId AND cri.siteId = :releaseSiteId AND cri.siteId = s.siteId AND cri.isActive = true AND cri.targetType = s.objectType AND cri.targetId = s.objectId)')->
				setParameter('releaseId', $criteria->releaseId)->
				setParameter('releaseSiteId', $effectiveSiteId);
		}
	}

	/**
	 * Active release bundles per target, loaded in one query (no N+1).
	 *
	 * @param list<ContentPublishingState> $rows
	 *
	 * @return array<string,list<int>>
	 */
	private function loadReleaseIdsByTarget(array $rows): array
	{
		if ([] === $rows) {
			return [];
		}
		$ids = [];
		$siteIds = [];
		foreach ($rows as $row) {
			$ids[] = $row->getObjectId();
			$siteIds[] = $row->getSiteId();
		}
		$items = $this->entityManager->createQueryBuilder()->
			select('cri.releaseId AS releaseId, cri.targetType AS targetType, cri.targetId AS targetId, cri.siteId AS siteId')->
			from(ContentReleaseItem::class, 'cri')->
			where('cri.isActive = true AND cri.targetId IN (:ids) AND cri.siteId IN (:siteIds)')->
			setParameter('ids', array_values(array_unique($ids)))->
			setParameter('siteIds', array_values(array_unique($siteIds)))->
			getQuery()->getArrayResult();

		$siteByKey = [];
		foreach ($rows as $row) {
			$siteByKey[$row->getObjectType().':'.$row->getObjectId()] = $row->getSiteId();
		}
		$result = [];
		foreach ($items as $item) {
			$key = $item['targetType'].':'.(int) $item['targetId'];
			if (($siteByKey[$key] ?? null) !== (int) $item['siteId']) {
				continue;
			}
			$result[$key][] = (int) $item['releaseId'];
		}

		return $result;
	}

	/** @return array{title:?string, editorUrl:?string} */
	private function extractTitleAndUrl(string $objectType, int $id, DbObject $entity): array
	{
		if ($entity instanceof Page) {
			$slug = $entity->getSlug();
			$title = $entity->getTitle();
			$safePath = $this->sanitizeEditorRelativePath($slug);

			return [
				'title' => '' !== $title ? $title : ($slug ?? 'Page #'.$id),
				'editorUrl' => null !== $safePath ? $safePath.'?edit=1' : '/admin/pages',
			];
		}
		if ($entity instanceof CustomContentEntry) {
			$path = $entity->getPath();
			$title = $entity->getTitle();
			$safePath = $this->sanitizeEditorRelativePath($path);

			return [
				'title' => '' !== $title ? $title : 'Entry #'.$id,
				'editorUrl' => null !== $safePath ? $safePath.'?edit=1' : '/admin/content',
			];
		}
		if ($entity instanceof AbstractDigitalAsset) {
			$title = $entity->getTitle();

			return [
				'title' => '' !== $title ? $title : 'Asset #'.$id,
				'editorUrl' => '/admin/assets?assetId='.$id,
			];
		}
		if ($entity instanceof Template) {
			$title = $entity->getTitle();

			return [
				'title' => null !== $title && '' !== $title ? $title : 'Template #'.$id,
				'editorUrl' => '/admin/templates',
			];
		}
		if ($entity instanceof Shell) {
			$name = $entity->getName();

			return [
				'title' => '' !== $name ? $name : 'Shell #'.$id,
				'editorUrl' => '/admin/shells',
			];
		}
		if ($entity instanceof Lexeme) {
			$key = $entity->getProperties()->get('key')?->getValue();

			return [
				'title' => is_string($key) && '' !== $key ? $key : 'Lexeme #'.$id,
				'editorUrl' => '/admin/lexemes',
			];
		}
		if ($entity instanceof Site) {
			$domain = $entity->getProperties()->get(Site::DOMAIN_PROPERTY_KEY)?->getValue();

			return [
				'title' => is_string($domain) && '' !== $domain ? $domain.' (Home)' : 'Site Home #'.$id,
				'editorUrl' => '/?edit=1',
			];
		}

		$rawTitle = $entity->getProperties()->get('title')?->getValue() ?? $entity->getProperties()->get('name')?->getValue();

		return [
			'title' => is_string($rawTitle) && '' !== $rawTitle ? $rawTitle : ucfirst($objectType).' #'.$id,
			'editorUrl' => null,
		];
	}

	private function sanitizeEditorRelativePath(?string $raw): ?string
	{
		if (null === $raw) {
			return null;
		}
		$trimmed = trim($raw);
		if ('' === $trimmed || str_contains($trimmed, '\\') || str_contains($trimmed, "\r") || str_contains($trimmed, "\n") || str_contains($trimmed, '://')) {
			return null;
		}
		$clean = ltrim($trimmed, '/');

		return '' !== $clean ? '/'.$clean : null;
	}
}
