<?php

declare(strict_types=1);

namespace iikiti\CMS\Security;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Entity\Object\UserGroup;
use iikiti\CMS\Manager\UserRoleManager;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Object\UserGroupRepository;
use iikiti\CMS\Repository\RoleRepository;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;

/**
 * Resolves whether a user has a given permission on an object type.
 *
 * Permission resolution order:
 * 1. ROLE_SYSTEM always grants access (system-level override). This check
 *    uses the expanded role set (after hierarchy resolution) so that any
 *    role inheriting ROLE_SYSTEM via the hierarchy also grants access.
 * 2. Check user's reachable roles (expanded via RoleHierarchy, including
 *    wildcard-inherited roles) against Role entities' permissions
 *    (default + custom).
 * 3. Check user's group memberships against UserGroup ACL permissions.
 * 4. Deny by default.
 *
 * Roles provide the permission template; user groups provide ACL overrides.
 */
class PermissionChecker
{
	/** @var list<string> */
	private const array GLOBAL_PROTECTED_OBJECT_TYPES = [
		'user',
		'site',
		'role',
		'application',
		'plugin',
		'*',
	];

	public function __construct(
		private readonly RoleRepository $roleRepository,
		private readonly EntityManagerInterface $entityManager,
		private readonly RoleHierarchyInterface $roleHierarchy,
		private readonly ?UserGroupMembershipService $membershipService = null,
	) {
	}

	/**
	 * Check if the user has the given permission on the object type.
	 *
	 * @param string     $objectType Short entity type (e.g. 'User', 'Page', 'Application')
	 * @param string     $action     Action name (e.g. 'read', 'write', 'delete')
	 * @param mixed|null $object     Optional object instance for fine-grained checks
	 */
	public function canAccess(User $user, string $objectType, string $action, mixed $object = null): bool
	{
		$siteId = SiteRegistry::hasCurrent() ? (SiteRegistry::getCurrent()->getId() ?? 0) : 0;
		$siteId = (string) $siteId;

		$roleEnums = $user->getRegistrationRoles($siteId);
		$roleValues = UserRoleManager::convertEnumsToStrings($roleEnums);

		// Expand roles through the hierarchy (including wildcards) so that
		// inherited and wildcard-matched roles are checked consistently with
		// Symfony voter checks. Symfony 8.2's native RoleHierarchy resolves
		// wildcard patterns at runtime.
		$reachableRoles = $this->roleHierarchy->getReachableRoleNames($roleValues);

		if (in_array('ROLE_SYSTEM', $reachableRoles, true)) {
			return true;
		}

		if ($this->checkRolePermissions($reachableRoles, $objectType, $action)) {
			return true;
		}

		if ($this->checkGroupPermissions($user, $objectType, $action, $object)) {
			return true;
		}

		return false;
	}

	/**
	 * @param array<int|string,string> $roleValues
	 */
	private function checkRolePermissions(array $roleValues, string $objectType, string $action): bool
	{
		foreach ($roleValues as $value) {
			$role = $this->roleRepository->findByValue($value);
			if (null === $role) {
				continue;
			}

			if ($role->can($objectType, $action)) {
				return true;
			}
		}

		return false;
	}

	private function checkGroupPermissions(User $user, string $objectType, string $action, mixed $object = null): bool
	{
		$userId = $user->getId();
		if (null === $userId) {
			return false;
		}

		$groupIds = null !== $this->membershipService ?
			$this->membershipService->getEffectiveGroupIdsForUser((int) $userId) :
			array_values(array_filter(array_map(static fn (string $v): int => (int) $v, $this->getUserGroupIds($user)), static fn (int $id): bool => $id > 0));

		if ([] === $groupIds) {
			return false;
		}

		$currentSiteId = SiteRegistry::hasCurrent() ? (int) (SiteRegistry::getCurrent()->getId() ?? 0) : 0;
		$normalizedType = strtolower($objectType);
		$objectId = $object instanceof DbObject ? $object->getId() : null;
		$objectSiteId = $object instanceof DbObject ? (int) $object->getSiteId() : null;

		/** @var UserGroupRepository $groupRepo */
		$groupRepo = $this->entityManager->getRepository(UserGroup::class);
		$groups = $groupRepo->findBy(['id' => $groupIds], null, null, null, ['filterBySite' => false]);

		foreach ($groups as $group) {
			if (!$group instanceof UserGroup) {
				continue;
			}
			$groupSiteId = (int) $group->getSiteId();
			// Site-scoped groups can only grant permissions within their own site
			// and can never grant permissions on global-protected entity types.
			if ($groupSiteId > 0) {
				if ($groupSiteId !== $currentSiteId) {
					continue;
				}
				if (in_array($normalizedType, self::GLOBAL_PROTECTED_OBJECT_TYPES, true)) {
					continue;
				}
				if (null !== $objectSiteId && $objectSiteId !== $groupSiteId) {
					continue;
				}
			}

			$canAccess = $group->can($objectType, $action, null !== $objectId ? (string) $objectId : null);
			if ($canAccess) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @return array<int,string>
	 */
	private function getUserGroupIds(User $user): array
	{
		$value = $user->getProperties()->get('groups')?->getValue();

		return is_array($value) ? array_values($value) : [];
	}
}
