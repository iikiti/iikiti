<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Publishing;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\Content\ContentPublishingState;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Entity\Workflow\WorkflowInstance;
use iikiti\CMS\Entity\Workflow\WorkflowTask;
use iikiti\CMS\Manager\UserRoleManager;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Content\ContentPublishingStateRepository;
use iikiti\CMS\Security\PermissionChecker;
use iikiti\CMS\Security\SectionAccessDecision;
use iikiti\CMS\Security\SectionAccessEvaluator;
use iikiti\CMS\Workflow\Policy\WorkflowAccessPolicy;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;

/**
 * Authoritative per-object and per-workflow-state visibility guard.
 *
 * Enforces 404 Not Found (never 403) when a user lacks access to a publishable
 * DbObject or its current workflow state (e.g., `draft`, `in_review`, `private`,
 * `scheduled`, `archived`).
 */
final readonly class ContentObjectAccessGuard
{
	public function __construct(
		private ContentPublishingTypeRegistry $types,
		private ContentPublishingStateRepository $states,
		private PermissionChecker $permissionChecker,
		private WorkflowAccessPolicy $workflowAccess,
		private RoleHierarchyInterface $roleHierarchy,
		private EntityManagerInterface $entityManager,
		private ?SectionAccessEvaluator $sectionAccessEvaluator = null,
	) {
	}

	public function assertCanViewOrNotFound(
		?User $user,
		DbObject $object,
		?Site $site = null,
		?\DateTimeImmutable $at = null,
	): void {
		if (!$this->canView($user, $object, $site, $at)) {
			throw new NotFoundHttpException('Content not found.');
		}
	}

	public function isPubliclyLive(DbObject $object, ?\DateTimeImmutable $at = null): bool
	{
		if (null !== $this->sectionAccessEvaluator && !$this->sectionAccessEvaluator->isPubliclyAccessible($object)) {
			return false;
		}

		return $this->isPublishedAt($object, $at);
	}

	public function isPublishedAt(DbObject $object, ?\DateTimeImmutable $at = null): bool
	{
		$type = $this->types->forObject($object);
		if (null === $type) {
			return true;
		}

		$now = $at ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$isPublished = $object->isPublished();
		$publishAt = $object->getPublishAt();
		$unpublishAt = $object->getUnpublishAt();

		if (null === $isPublished) {
			return true;
		}

		if (null !== $unpublishAt && $unpublishAt <= $now) {
			return false;
		}

		if ($isPublished) {
			return true;
		}

		return null !== $at && null !== $publishAt && $publishAt <= $at;
	}

	public function evaluateSectionAccess(?User $user, DbObject $object, ?Site $site = null): SectionAccessDecision
	{
		if (null === $this->sectionAccessEvaluator) {
			return SectionAccessDecision::ALLOW;
		}

		return $this->sectionAccessEvaluator->evaluate($user, $object, $site);
	}

	public function canView(
		?User $user,
		DbObject $object,
		?Site $site = null,
		?\DateTimeImmutable $at = null,
	): bool {
		$resolvedSite = $site ?? (SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null);
		$type = $this->types->forObject($object);
		if (null === $type) {
			return SectionAccessDecision::ALLOW === $this->evaluateSectionAccess($user, $object, $resolvedSite);
		}

		$objectSiteId = (int) $object->getSiteId();
		if (null !== $resolvedSite && null !== $resolvedSite->getId() && 0 !== $objectSiteId && $objectSiteId !== (int) $resolvedSite->getId()) {
			if (!$user instanceof User || !$this->workflowAccess->isGlobalAdmin($user)) {
				return false;
			}
		}

		// Published objects must also pass per-section/intranet access control.
		if ($this->isPublishedAt($object, $at)) {
			return SectionAccessDecision::ALLOW === $this->evaluateSectionAccess($user, $object, $resolvedSite);
		}

		if (!$user instanceof User) {
			return false;
		}

		if ($this->workflowAccess->isGlobalAdmin($user)) {
			return true;
		}
		if (null !== $resolvedSite && $this->workflowAccess->canManageSite($user, $resolvedSite)) {
			return true;
		}

		// Resolve workflow place visibility metadata when an active instance exists.
		$objectId = $object->getId();
		$state = null !== $objectId ? $this->states->findByObjectId((int) $objectId) : null;
		$visibility = $this->resolvePlaceVisibility($state);

		if (true === ($visibility['public'] ?? false)) {
			return true;
		}

		if (true === ($visibility['allowCreator'] ?? false) && null !== $object->getCreatorId() && (string) $object->getCreatorId() === (string) $user->getId()) {
			return true;
		}

		if (true === ($visibility['allowTaskAssignee'] ?? false) && null !== $state && null !== ($instance = $state->getActiveWorkflowInstance())) {
			if ($this->isTaskAssignee($user, $instance, $state->getLifecycleState())) {
				return true;
			}
		}

		$requiredPermissions = is_array($visibility['permissions'] ?? null) && [] !== $visibility['permissions'] ?
			$visibility['permissions'] :
			['write'];

		foreach ($requiredPermissions as $perm) {
			if (is_string($perm) && $this->permissionChecker->canAccess($user, $type->permissionObjectType, $perm, $object)) {
				return true;
			}
		}

		$allowedRoles = $visibility['roles'] ?? [];
		if (is_array($allowedRoles) && [] !== $allowedRoles && null !== $resolvedSite && null !== $resolvedSite->getId()) {
			$roleEnums = $user->getRegistrationRoles((string) $resolvedSite->getId());
			$reachable = $this->roleHierarchy->getReachableRoleNames(UserRoleManager::convertEnumsToStrings($roleEnums));
			foreach ($allowedRoles as $role) {
				if (is_string($role) && in_array($role, $reachable, true)) {
					return true;
				}
			}
		}

		return false;
	}

	/** @return array<string,mixed> */
	private function resolvePlaceVisibility(?ContentPublishingState $state): array
	{
		$instance = $state?->getActiveWorkflowInstance();
		if (!$instance instanceof WorkflowInstance) {
			return ['public' => false, 'permissions' => ['write'], 'allowCreator' => true];
		}

		$lifecycleState = $state->getLifecycleState();
		$placeKey = '' !== $lifecycleState ? $lifecycleState : 'draft';
		$graph = $instance->getDefinitionVersion()->getGraph();
		foreach ($graph['places'] ?? [] as $place) {
			if (is_array($place) && ($place['id'] ?? null) === $placeKey) {
				$meta = $place['metadata'] ?? [];
				if (is_array($meta['visibility'] ?? null)) {
					return $meta['visibility'];
				}
				if (true === ($meta['liveState'] ?? false)) {
					return ['public' => true];
				}
				$defaults = ['public' => false, 'permissions' => ['write'], 'allowCreator' => true];
				if (isset($meta['humanTask'])) {
					$defaults['allowTaskAssignee'] = true;
				}

				return $defaults;
			}
		}

		return ['public' => false, 'permissions' => ['write'], 'allowCreator' => true];
	}

	private function isTaskAssignee(User $user, WorkflowInstance $instance, string $placeKey): bool
	{
		$site = $instance->getSite();
		$tasks = $this->entityManager->getRepository(WorkflowTask::class)->findBy([
			'instance' => $instance,
			'placeKey' => $placeKey,
			'status' => ['open', 'claimed'],
		]);
		foreach ($tasks as $task) {
			if ($task->getAssigneeUser()?->getId() === $user->getId()) {
				return true;
			}
			if ($task->getClaimedBy()?->getId() === $user->getId()) {
				return true;
			}
			$roleKey = $task->getAssigneeRoleKey();
			if ('open' === $task->getStatus() && null !== $roleKey && null !== $site && $this->workflowAccess->canActAsSiteRole($user, $site, $roleKey)) {
				return true;
			}
		}

		return false;
	}
}
