<?php

declare(strict_types=1);

namespace iikiti\CMS\Controller\Api\Admin;

use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Entity\Object\UserGroup;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Object\UserGroupRepository;
use iikiti\CMS\Repository\Object\UserRepository;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\CMS\Security\SudoModeGuard;
use iikiti\CMS\Security\UserGroupMembershipService;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[AsController]
#[IsGranted('ROLE_SITE_MANAGER')]
#[Route('/api/admin/user-groups/{id}/members', requirements: ['id' => '\d+'])]
final readonly class UserGroupMembershipController
{
	private const int MAX_BATCH_USER_IDS = 500;

	public function __construct(
		private UserGroupRepository $groups,
		private UserRepository $users,
		private UserGroupMembershipService $memberships,
		private SiteAccessPolicy $siteAccessPolicy,
		private Security $security,
		private SudoModeGuard $sudoModeGuard,
	) {
	}

	#[Route('', name: 'api_admin_user_group_members_list', methods: ['GET'])]
	public function list(int $id, Request $request): JsonResponse
	{
		$group = $this->resolveAuthorizedGroup($id);
		$page = max(1, $request->query->getInt('page', 1));
		$itemsPerPage = max(1, min(100, $request->query->getInt('itemsPerPage', 25)));
		$search = $request->query->getString('search', '');

		$actor = $this->security->getUser();
		$groupSiteId = (int) $group->getSiteId();
		$restrictToSiteId = $actor instanceof User && !$this->siteAccessPolicy->isGlobalAdmin($actor) ?
			($groupSiteId > 0 ? $groupSiteId : null) :
			null;

		return new JsonResponse($this->memberships->listMembers($group, $page, $itemsPerPage, '' !== $search ? $search : null, $restrictToSiteId));
	}

	#[Route('', name: 'api_admin_user_group_members_add', methods: ['POST'])]
	public function add(int $id, Request $request): JsonResponse
	{
		$group = $this->resolveAuthorizedGroup($id, mutating: true);
		$this->sudoModeGuard->requireRecentAuthentication();

		try {
			$payload = json_decode($request->getContent(), true, 16, JSON_THROW_ON_ERROR);
		} catch (\JsonException) {
			throw new BadRequestHttpException('Invalid JSON payload.');
		}

		if (!\is_array($payload) || !\is_array($payload['userIds'] ?? null)) {
			throw new BadRequestHttpException('Expected "userIds" array.');
		}

		if (\count($payload['userIds']) > self::MAX_BATCH_USER_IDS) {
			throw new BadRequestHttpException(sprintf('At most %d userIds may be added per request.', self::MAX_BATCH_USER_IDS));
		}

		$candidateIds = [];
		foreach ($payload['userIds'] as $rawUserId) {
			if (is_numeric($rawUserId) && (int) $rawUserId > 0) {
				$candidateIds[] = (int) $rawUserId;
			}
		}
		$candidateIds = array_values(array_unique($candidateIds));
		$validUserIds = [];
		if ([] !== $candidateIds) {
			$actor = $this->security->getUser();
			$isGlobalAdmin = $actor instanceof User && $this->siteAccessPolicy->isGlobalAdmin($actor);
			$groupSiteId = $group->getSiteId();
			$foundUsers = $this->users->findBy(['id' => $candidateIds], null, null, null, ['filterBySite' => false]);
			foreach ($foundUsers as $foundUser) {
				if (null === $foundUser->getId()) {
					continue;
				}
				if (!$isGlobalAdmin && $groupSiteId > 0 && !$foundUser->registeredToSite($groupSiteId)) {
					continue;
				}
				$validUserIds[] = (int) $foundUser->getId();
			}
		}

		$added = $this->memberships->addManualMembers($group, $validUserIds);

		return new JsonResponse(['added' => $added], Response::HTTP_OK);
	}

	#[Route('/{userId}', name: 'api_admin_user_group_members_remove', requirements: ['userId' => '\d+'], methods: ['DELETE'])]
	public function remove(int $id, int $userId): JsonResponse
	{
		$group = $this->resolveAuthorizedGroup($id, mutating: true);
		$this->sudoModeGuard->requireRecentAuthentication();
		$result = $this->memberships->removeManualMember($group, $userId);

		return new JsonResponse($result, Response::HTTP_OK);
	}

	private function resolveAuthorizedGroup(int $id, bool $mutating = false): UserGroup
	{
		$group = $this->groups->find($id, null, null, ['filterBySite' => false]);
		if (!$group instanceof UserGroup) {
			throw new NotFoundHttpException('User group not found.');
		}

		$user = $this->security->getUser();
		if (!$user instanceof User) {
			throw new AccessDeniedHttpException('Authentication required.');
		}

		if ($this->siteAccessPolicy->isGlobalAdmin($user)) {
			return $group;
		}

		if ($mutating && ($group->isSystem() || [] !== $group->getPermissions())) {
			throw new AccessDeniedHttpException('Only global administrators can modify memberships of system or ACL-bearing groups.');
		}

		if (!SiteRegistry::hasCurrent()) {
			throw new AccessDeniedHttpException('Site context is required.');
		}
		$currentSite = SiteRegistry::getCurrent();
		$currentSiteId = null !== $currentSite->getId() ? (int) $currentSite->getId() : 0;
		$groupSiteId = (int) $group->getSiteId();

		if ($groupSiteId <= 0 || $groupSiteId !== $currentSiteId || !$this->siteAccessPolicy->canManageSite($user, $currentSite, ['ROLE_SITE_MANAGER', 'ROLE_ADMIN', 'ROLE_SYSTEM'])) {
			throw new AccessDeniedHttpException('You do not have permission to manage members of this user group.');
		}

		return $group;
	}
}
