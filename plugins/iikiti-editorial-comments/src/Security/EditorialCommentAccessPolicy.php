<?php

declare(strict_types=1);

namespace iikiti\Extension\EditorialComments\Security;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\Content\ContentPublishingState;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\ApiToken;
use iikiti\CMS\Entity\Object\ReusableBlock;
use iikiti\CMS\Entity\Object\Shell;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\Template;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Entity\Object\UserGroup;
use iikiti\CMS\Entity\Workflow\WorkflowTask;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Security\PermissionChecker;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\CMS\Workflow\Policy\WorkflowAccessPolicy;
use iikiti\Extension\EditorialComments\EditorialCommentsBundle;
use iikiti\Extension\EditorialComments\Entity\EditorialComment;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final readonly class EditorialCommentAccessPolicy
{
	public const array VALID_CONTEXT_TYPES = ['object', 'template', 'reusable_block'];

	public function __construct(
		private EntityManagerInterface $entityManager,
		private PermissionChecker $permissionChecker,
		private SiteAccessPolicy $siteAccessPolicy,
		private PluginActivationChecker $activationChecker,
		private ?WorkflowAccessPolicy $workflowAccessPolicy = null,
	) {
	}

	public function assertPluginActive(Site $site): void
	{
		if (!$this->activationChecker->isActiveForSite(EditorialCommentsBundle::PLUGIN_SLUG, $site)) {
			throw new NotFoundHttpException('Editorial comments plugin is not active for this site.');
		}
	}

	public function assertValidContextType(string $contextType): string
	{
		$normalized = strtolower(trim($contextType));
		if (!in_array($normalized, self::VALID_CONTEXT_TYPES, true)) {
			throw new NotFoundHttpException('Unsupported editorial comment target type.');
		}

		return $normalized;
	}

	public function resolveTargetForSite(string $contextType, int $contextId, Site $site): DbObject
	{
		$normalizedType = $this->assertValidContextType($contextType);
		$target = $this->entityManager->find(DbObject::class, $contextId);
		if (!$target instanceof DbObject) {
			throw new NotFoundHttpException('Target object not found.');
		}

		$siteId = (int) ($site->getId() ?? 0);
		$targetSiteId = (int) $target->getSiteId();
		if ($siteId <= 0 || $targetSiteId !== $siteId) {
			throw new NotFoundHttpException('Target object not found.');
		}

		$matchesSubtype = match ($normalizedType) {
			'template' => $target instanceof Template || $target instanceof Shell,
			'reusable_block' => $target instanceof ReusableBlock,
			'object' => !($target instanceof Template ||
				$target instanceof Shell ||
				$target instanceof ReusableBlock ||
				$target instanceof User ||
				$target instanceof UserGroup ||
				$target instanceof ApiToken ||
				$target instanceof Site),
			default => false,
		};
		if (!$matchesSubtype) {
			throw new NotFoundHttpException('Target object not found.');
		}

		return $target;
	}

	public function assertCanSearchMentionableUsers(User $actor, Site $site): void
	{
		$this->assertPluginActive($site);
		if (!$actor->isActive()) {
			throw new AccessDeniedHttpException('Inactive users cannot search mentionable users.');
		}
		if ($this->siteAccessPolicy->isGlobalAdmin($actor)) {
			return;
		}
		$siteId = (int) ($site->getId() ?? 0);
		if ($siteId <= 0 || !$actor->registeredToSite($siteId)) {
			throw new AccessDeniedHttpException('You do not have access to this site.');
		}
		if ($this->siteAccessPolicy->hasSiteRole($actor, $site, 'ROLE_AUTHOR')) {
			return;
		}
		if ($this->hasAnyEditorialWritePermission($actor) || $this->hasAnyActiveTaskOnSite($actor, $site)) {
			return;
		}

		throw new AccessDeniedHttpException('You do not have permission to search mentionable users on this site.');
	}

	public function isMentionableEditorialUser(User $user, Site $site): bool
	{
		if (!$user->isActive()) {
			return false;
		}
		if ($this->siteAccessPolicy->isGlobalAdmin($user)) {
			return true;
		}
		$siteId = (int) ($site->getId() ?? 0);
		if ($siteId <= 0 || !$user->registeredToSite($siteId)) {
			return false;
		}

		return $this->siteAccessPolicy->hasSiteRole($user, $site, 'ROLE_AUTHOR');
	}

	public function assertCanReviewTarget(User $actor, string $contextType, int $contextId, Site $site): void
	{
		$this->assertPluginActive($site);
		$this->resolveTargetForSite($contextType, $contextId, $site);

		if (!$actor->isActive()) {
			throw new AccessDeniedHttpException('Inactive users cannot review editorial comments.');
		}
		if ($this->siteAccessPolicy->isGlobalAdmin($actor)) {
			return;
		}
		if (!$actor->registeredToSite((int) ($site->getId() ?? 0))) {
			throw new AccessDeniedHttpException('You do not have access to this site.');
		}

		$canEdit = match ($contextType) {
			'reusable_block' => $this->permissionChecker->canAccess($actor, 'ReusableBlock', 'write') ||
				$this->permissionChecker->canAccess($actor, 'Template', 'write'),
			'object' => $this->permissionChecker->canAccess($actor, 'Page', 'write') ||
				$this->permissionChecker->canAccess($actor, 'CustomContentEntry', 'write'),
			default => $this->permissionChecker->canAccess($actor, 'Page', 'write') ||
				$this->permissionChecker->canAccess($actor, 'Template', 'write'),
		};
		if ($canEdit) {
			return;
		}

		if ($this->isActiveReviewTaskAssignee($actor, $contextId, $site)) {
			return;
		}

		throw new AccessDeniedHttpException('You do not have permission to review editorial comments on this item.');
	}

	public function canMutateComment(User $actor, EditorialComment $comment, Site $site): bool
	{
		$siteId = (int) ($site->getId() ?? 0);
		if (!$actor->isActive() || $siteId <= 0 || $comment->getSiteId() !== $siteId) {
			return false;
		}
		if ($this->siteAccessPolicy->isGlobalAdmin($actor)) {
			return true;
		}
		if (!$actor->registeredToSite($siteId)) {
			return false;
		}

		$actorId = (int) ($actor->getId() ?? 0);
		if ($actorId > 0 && $comment->getAuthorUserId() === $actorId) {
			return true;
		}

		return $this->permissionChecker->canAccess($actor, 'Site', 'write');
	}

	public function canManageSettings(User $actor, Site $site): bool
	{
		if (!$actor->isActive()) {
			return false;
		}
		if ($this->siteAccessPolicy->isGlobalAdmin($actor)) {
			return true;
		}

		return $actor->registeredToSite((int) ($site->getId() ?? 0)) &&
			$this->permissionChecker->canAccess($actor, 'Site', 'write');
	}

	private function hasAnyEditorialWritePermission(User $actor): bool
	{
		return $this->permissionChecker->canAccess($actor, 'Page', 'write') ||
			$this->permissionChecker->canAccess($actor, 'Template', 'write') ||
			$this->permissionChecker->canAccess($actor, 'ReusableBlock', 'write') ||
			$this->permissionChecker->canAccess($actor, 'CustomContentEntry', 'write') ||
			$this->permissionChecker->canAccess($actor, 'Site', 'write');
	}

	private function hasAnyActiveTaskOnSite(User $actor, Site $site): bool
	{
		$actorId = (int) ($actor->getId() ?? 0);
		$tasks = $this->entityManager->getRepository(WorkflowTask::class)->findBy([
			'site' => $site,
			'status' => ['open', 'claimed'],
		]);
		foreach ($tasks as $task) {
			if ((int) ($task->getAssigneeUser()?->getId() ?? 0) === $actorId || (int) ($task->getClaimedBy()?->getId() ?? 0) === $actorId) {
				return true;
			}
			$roleKey = $task->getAssigneeRoleKey();
			if ('open' === $task->getStatus() && null !== $roleKey && $this->canActAsSiteRole($actor, $site, $roleKey)) {
				return true;
			}
		}

		return false;
	}

	private function isActiveReviewTaskAssignee(User $actor, int $contextId, Site $site): bool
	{
		$siteId = (int) ($site->getId() ?? 0);
		$state = $this->entityManager->getRepository(ContentPublishingState::class)->findOneBy([
			'siteId' => $siteId,
			'objectId' => $contextId,
		]);
		if (!$state instanceof ContentPublishingState || 'in_review' !== $state->getLifecycleState()) {
			return false;
		}
		$instance = $state->getActiveWorkflowInstance();
		if (null === $instance || null === $instance->getId()) {
			return false;
		}

		$tasks = $this->entityManager->getRepository(WorkflowTask::class)->findBy([
			'instance' => $instance,
			'status' => ['open', 'claimed'],
		]);
		$actorId = (int) ($actor->getId() ?? 0);
		foreach ($tasks as $task) {
			if ((int) ($task->getAssigneeUser()?->getId() ?? 0) === $actorId || (int) ($task->getClaimedBy()?->getId() ?? 0) === $actorId) {
				return true;
			}
			$roleKey = $task->getAssigneeRoleKey();
			if ('open' === $task->getStatus() && null !== $roleKey && $this->canActAsSiteRole($actor, $site, $roleKey)) {
				return true;
			}
		}

		return false;
	}

	private function canActAsSiteRole(User $actor, Site $site, string $roleKey): bool
	{
		if (null !== $this->workflowAccessPolicy) {
			return $this->workflowAccessPolicy->canActAsSiteRole($actor, $site, $roleKey);
		}

		return $this->siteAccessPolicy->hasSiteRole($actor, $site, $roleKey);
	}
}
