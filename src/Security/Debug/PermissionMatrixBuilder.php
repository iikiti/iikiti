<?php

declare(strict_types=1);

namespace iikiti\CMS\Security\Debug;

use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Entity\Object\UserGroup;
use iikiti\CMS\Entity\Role;
use iikiti\CMS\Manager\UserRoleManager;
use iikiti\CMS\Profiler\ProfilerTimer;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\CMS\Repository\Object\UserGroupRepository;
use iikiti\CMS\Repository\RoleRepository;
use iikiti\CMS\Security\DynamicRoleHierarchy;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\CMS\Security\UserGroupMembershipService;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;

/**
 * Builds the read-only Visual ACL Matrix combining Role permission templates
 * (with hierarchy/wildcard provenance), UserGroup ACL rules (with site-scope
 * and global-protected guard indicators), and optional per-user highlights.
 */
final readonly class PermissionMatrixBuilder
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

	/** @var list<string> */
	private const array CORE_OBJECT_TYPES = [
		'page',
		'template',
		'reusableblock',
		'customcontententry',
		'digitalassetfolder',
		'taxonomy',
		'navigationmenu',
		'user',
		'user_group',
		'role',
		'site',
		'site_group',
		'application',
		'plugin',
		'search',
		'audit_log',
		'lexeme',
	];

	public function __construct(
		private RoleRepository $roleRepository,
		private UserGroupRepository $userGroupRepository,
		private RoleHierarchyInterface $roleHierarchy,
		private DynamicRoleHierarchy $dynamicRoleHierarchy,
		private UserGroupMembershipService $membershipService,
		private SiteRepository $siteRepository,
		private SiteAccessPolicy $siteAccessPolicy,
		private ?ProfilerTimer $profilerTimer = null,
	) {
	}

	/**
	 * Resolves and authorizes the effective site ID for the viewer without
	 * leaking user existence on unauthorized sites.
	 */
	public function resolveAuthorizedSiteId(User $viewer, ?int $siteId): int
	{
		$isGlobalAdmin = $this->siteAccessPolicy->isGlobalAdmin($viewer);
		if (null === $siteId) {
			if ($isGlobalAdmin) {
				return 0;
			}
			$manageable = $this->siteAccessPolicy->getManageableSites($viewer, ['ROLE_ADMIN', 'ROLE_SYSTEM']);
			$firstSite = $manageable[0] ?? null;
			$firstId = $firstSite?->getId();
			if (null === $firstId || (int) $firstId <= 0) {
				throw new AccessDeniedException('You do not manage any site.');
			}

			return (int) $firstId;
		}

		if ($siteId > 0) {
			$loadedSite = $this->siteRepository->find($siteId, null, null, ['filterBySite' => false]);
			if (!$loadedSite instanceof Site) {
				throw new AccessDeniedException(sprintf('Site #%d does not exist or is inaccessible.', $siteId));
			}
			if (!$isGlobalAdmin && !$this->siteAccessPolicy->canManageSite($viewer, $loadedSite, ['ROLE_ADMIN', 'ROLE_SYSTEM'])) {
				throw new AccessDeniedException('You do not have permission to inspect ACLs for this site.');
			}

			return $siteId;
		}

		if (!$isGlobalAdmin) {
			throw new AccessDeniedException('Global administrator privileges are required to inspect the global ACL matrix.');
		}

		return 0;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function build(
		User $viewer,
		?int $siteId = null,
		?User $highlightUser = null,
		?string $search = null,
		?string $objectTypeFilter = null,
	): array {
		$callback = fn (): array => $this->doBuild($viewer, $siteId, $highlightUser, $search, $objectTypeFilter);

		return null !== $this->profilerTimer ?
			$this->profilerTimer->measure('iikiti.security.permission_matrix', $callback, 'security') :
			$callback();
	}

	/**
	 * @return array<string, mixed>
	 */
	private function doBuild(
		User $viewer,
		?int $siteId,
		?User $highlightUser,
		?string $search,
		?string $objectTypeFilter,
	): array {
		$isGlobalAdmin = $this->siteAccessPolicy->isGlobalAdmin($viewer);
		$resolvedSiteId = $this->resolveAuthorizedSiteId($viewer, $siteId);
		$site = null;

		if ($resolvedSiteId > 0) {
			$loadedSite = $this->siteRepository->find($resolvedSiteId, null, null, ['filterBySite' => false]);
			$site = $loadedSite instanceof Site ? $loadedSite : null;
		}

		if (null !== $highlightUser && !$isGlobalAdmin) {
			// Strict site-specific check: User::registeredToSite() merges global roles.
			if ([] === $highlightUser->getSiteRoles($resolvedSiteId) || $this->siteAccessPolicy->isGlobalAdmin($highlightUser)) {
				throw new AccessDeniedException('You cannot inspect a user outside your authorized site scope.');
			}
		}

		$normalizedSearch = null !== $search ? strtolower(trim($search)) : '';
		$normalizedTypeFilter = null !== $objectTypeFilter ? strtolower(trim($objectTypeFilter)) : '';

		/** @var list<Role> $roles */
		$roles = $this->roleRepository->findBy([], ['id' => 'ASC']);
		$rolesByValue = [];
		foreach ($roles as $role) {
			$rolesByValue[$role->getValue()] = $role;
		}

		/** @var list<UserGroup> $allGroups */
		$allGroups = $this->userGroupRepository->findBy([], ['id' => 'ASC'], null, null, ['filterBySite' => false]);
		$scopedGroups = [];
		$scopedGroupIdsMap = [];
		$groupIds = [];
		foreach ($allGroups as $group) {
			$gSiteId = (int) $group->getSiteId();
			if (0 === $resolvedSiteId) {
				if (0 !== $gSiteId) {
					continue;
				}
			} elseif (0 !== $gSiteId && $gSiteId !== $resolvedSiteId) {
				continue;
			}
			$scopedGroups[] = $group;
			if (null !== $group->getId()) {
				$gid = (int) $group->getId();
				$groupIds[] = $gid;
				$scopedGroupIdsMap[$gid] = true;
			}
		}

		$memberCounts = $this->membershipService->getMemberCountsForGroups($groupIds);

		$objectTypesMap = [];
		foreach (self::CORE_OBJECT_TYPES as $t) {
			$objectTypesMap[$t] = true;
		}
		$actionsMap = [];

		foreach ($roles as $role) {
			foreach ($role->getAllPermissions() as $type => $actions) {
				$lowerType = strtolower($type);
				if ('*' !== $lowerType) {
					$objectTypesMap[$lowerType] = true;
				}
				foreach ($actions as $action) {
					$actionsMap[strtolower($action)] = true;
				}
			}
		}

		foreach ($scopedGroups as $group) {
			foreach ($group->getPermissions() as $type => $byObject) {
				$lowerType = strtolower($type);
				if ('*' !== $lowerType) {
					$objectTypesMap[$lowerType] = true;
				}
				foreach ($byObject as $actions) {
					foreach ($actions as $action) {
						$actionsMap[strtolower($action)] = true;
					}
				}
			}
		}

		$objectTypes = array_keys($objectTypesMap);
		sort($objectTypes);
		$actions = array_keys($actionsMap);
		sort($actions);

		$displayObjectTypes = '' !== $normalizedTypeFilter ?
			array_values(array_filter($objectTypes, static fn (string $t): bool => $t === $normalizedTypeFilter)) :
			$objectTypes;

		$roleRows = [];
		foreach ($roles as $role) {
			$value = $role->getValue();
			if ('' !== $normalizedSearch && !str_contains(strtolower($role->getName()), $normalizedSearch) && !str_contains(strtolower($value), $normalizedSearch)) {
				continue;
			}

			$reachable = array_values(array_unique($this->roleHierarchy->getReachableRoleNames([$value])));
			$wildcardParents = $this->dynamicRoleHierarchy->getWildcardParents($value);
			$isSystemOverride = \in_array('ROLE_SYSTEM', $reachable, true);

			$cells = [];
			foreach ($displayObjectTypes as $objectType) {
				$cells[$objectType] = $this->computeRoleCell($role, $reachable, $rolesByValue, $wildcardParents, $objectType, $isSystemOverride);
			}

			$roleRows[] = [
				'id' => null !== $role->getId() ? (int) $role->getId() : null,
				'name' => $role->getName(),
				'value' => $value,
				'isDefault' => $role->isDefault(),
				'isHidden' => $role->isHidden(),
				'isSystemOverride' => $isSystemOverride,
				'reachableRoles' => $reachable,
				'wildcardParents' => $wildcardParents,
				'cells' => $cells,
			];
		}

		$groupRows = [];
		foreach ($scopedGroups as $group) {
			$gName = $group->getName() ?? '';
			$gLabel = $group->getLabel() ?? $gName;
			if ('' !== $normalizedSearch && !str_contains(strtolower($gName), $normalizedSearch) && !str_contains(strtolower($gLabel), $normalizedSearch)) {
				continue;
			}

			$gId = (int) ($group->getId() ?? 0);
			$gSiteId = (int) $group->getSiteId();
			$rules = [];
			foreach ($group->getPermissions() as $type => $byObject) {
				$lowerType = strtolower($type);
				if ('' !== $normalizedTypeFilter && $lowerType !== $normalizedTypeFilter && '*' !== $lowerType) {
					continue;
				}
				foreach ($byObject as $objectId => $permList) {
					$cleanActions = array_values($permList);
					$blocked = $gSiteId > 0 && \in_array($lowerType, self::GLOBAL_PROTECTED_OBJECT_TYPES, true);
					$rules[] = [
						'objectType' => $lowerType,
						'objectId' => (string) $objectId,
						'actions' => $cleanActions,
						'blockedByGlobalGuard' => $blocked,
						'blockedReason' => $blocked ?
							sprintf('Site-scoped group (#%d) cannot grant permissions on global-protected type "%s".', $gSiteId, $lowerType) :
							null,
					];
				}
			}

			$groupRows[] = [
				'id' => $gId,
				'name' => $gName,
				'label' => $gLabel,
				'description' => $group->getDescription(),
				'siteId' => $gSiteId,
				'scope' => $gSiteId > 0 ? 'site' : 'global',
				'isSystem' => $group->isSystem(),
				'isHidden' => $group->isHidden(),
				'memberCount' => $memberCounts[$gId] ?? 0,
				'rules' => $rules,
			];
		}

		$userSummary = null;
		if (null !== $highlightUser) {
			$userId = (int) ($highlightUser->getId() ?? 0);
			$globalRoles = array_values(UserRoleManager::convertEnumsToStrings($highlightUser->getGlobalRoles()));
			$siteRoles = $resolvedSiteId > 0 ? array_values(UserRoleManager::convertEnumsToStrings($highlightUser->getSiteRoles($resolvedSiteId))) : [];
			$effectiveInput = array_values(array_unique(array_merge($globalRoles, $siteRoles)));
			$reachable = array_values(array_unique($this->roleHierarchy->getReachableRoleNames($effectiveInput)));
			$allMemberships = $this->membershipService->getMembershipsWithSourcesForUser($userId);

			// Never leak other tenants' group memberships to site-scoped admins.
			$memberships = $isGlobalAdmin ?
				$allMemberships :
				array_values(array_filter(
					$allMemberships,
					static fn (array $m): bool => isset($scopedGroupIdsMap[$m['groupId']]),
				));

			$mfaPrefs = $highlightUser->getMultifactorPreferences() ?? [];
			$mfaProviders = $mfaPrefs['providers'] ?? null;
			$userSummary = [
				'id' => $userId,
				'username' => $highlightUser->getUsername() ?? '',
				'isActive' => $highlightUser->isActive(),
				'isMfaEnabled' => (bool) ($mfaPrefs['enabled'] ?? (\is_array($mfaProviders) && [] !== $mfaProviders)),
				'globalRoles' => $globalRoles,
				'siteRoles' => $siteRoles,
				'reachableRoles' => $reachable,
				'groupMemberships' => $memberships,
				'groupIds' => array_map(static fn (array $m): int => $m['groupId'], $memberships),
			];
		}

		$siteName = 'Global (All Sites)';
		if (null !== $site) {
			$rawSiteName = $site->getProperties()->get('name')?->getValue() ?? $site->getProperties()->get(Site::DOMAIN_PROPERTY_KEY)?->getValue();
			$siteName = \is_string($rawSiteName) && '' !== trim($rawSiteName) ? $rawSiteName : sprintf('Site #%d', $resolvedSiteId);
		}

		$viewerGlobalRoles = array_values(UserRoleManager::convertEnumsToStrings($viewer->getGlobalRoles()));
		$canImpersonate = $isGlobalAdmin && \in_array('ROLE_SUPER_ADMIN', $this->roleHierarchy->getReachableRoleNames($viewerGlobalRoles), true);

		return [
			'siteId' => $resolvedSiteId,
			'siteName' => $siteName,
			'isGlobalAdmin' => $isGlobalAdmin,
			'canImpersonate' => $canImpersonate,
			'objectTypes' => $objectTypes,
			'filteredObjectTypes' => $displayObjectTypes,
			'actions' => $actions,
			'globalProtectedObjectTypes' => self::GLOBAL_PROTECTED_OBJECT_TYPES,
			'roles' => $roleRows,
			'userGroups' => $groupRows,
			'highlightUser' => $userSummary,
		];
	}

	/**
	 * @param list<string>        $reachableRoles
	 * @param array<string, Role> $rolesByValue
	 * @param list<string>        $wildcardParents
	 *
	 * @return list<array{action: string, provenance: string, sourceRole: string}>
	 */
	private function computeRoleCell(
		Role $role,
		array $reachableRoles,
		array $rolesByValue,
		array $wildcardParents,
		string $objectType,
		bool $isSystemOverride,
	): array {
		$actionMap = [];

		if ($isSystemOverride) {
			$actionMap['*'] = [
				'action' => '*',
				'provenance' => 'system_override',
				'sourceRole' => 'ROLE_SYSTEM',
			];

			return array_values($actionMap);
		}

		$addActions = static function (array $perms, string $provenance, string $sourceRole) use (&$actionMap, $objectType): void {
			foreach (['*', $objectType] as $key) {
				if (!isset($perms[$key]) || !\is_array($perms[$key])) {
					continue;
				}
				foreach ($perms[$key] as $act) {
					$actStr = (string) $act;
					if (!isset($actionMap[$actStr])) {
						$actionMap[$actStr] = [
							'action' => $actStr,
							'provenance' => $provenance,
							'sourceRole' => $sourceRole,
						];
					}
				}
			}
		};

		// Direct default and custom permissions take provenance precedence.
		$addActions($role->getDefaultPermissions(), 'default', $role->getValue());
		$addActions($role->getCustomPermissions(), 'custom', $role->getValue());

		// Inherited permissions from reachable hierarchy roles.
		foreach ($reachableRoles as $reachableValue) {
			if ($reachableValue === $role->getValue()) {
				continue;
			}
			$parentRole = $rolesByValue[$reachableValue] ?? null;
			if (null === $parentRole) {
				continue;
			}
			$prov = \in_array($reachableValue, $wildcardParents, true) ? 'wildcard' : 'inherited';
			$addActions($parentRole->getDefaultPermissions(), $prov, $reachableValue);
			$addActions($parentRole->getCustomPermissions(), $prov, $reachableValue);
		}

		return array_values($actionMap);
	}
}
