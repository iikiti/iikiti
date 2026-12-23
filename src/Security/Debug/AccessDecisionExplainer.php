<?php

declare(strict_types=1);

namespace iikiti\CMS\Security\Debug;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Authentication\Token\AuthenticationToken;
use iikiti\CMS\Content\Revision\ContentAccessPolicy;
use iikiti\CMS\Entity\AbstractDigitalAsset;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\CustomContentEntry;
use iikiti\CMS\Entity\Object\DigitalAssetFolder;
use iikiti\CMS\Entity\Object\Page;
use iikiti\CMS\Entity\Object\ReusableBlock;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\Template;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Entity\Object\UserGroup;
use iikiti\CMS\Entity\Role;
use iikiti\CMS\Manager\UserRoleManager;
use iikiti\CMS\Profiler\ProfilerTimer;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\CMS\Repository\Object\UserGroupRepository;
use iikiti\CMS\Repository\Object\UserRepository;
use iikiti\CMS\Repository\RoleRepository;
use iikiti\CMS\Security\DynamicRoleHierarchy;
use iikiti\CMS\Security\PermissionChecker;
use iikiti\CMS\Security\SectionAccessDecision;
use iikiti\CMS\Security\SectionAccessEvaluator;
use iikiti\CMS\Security\SectionAccessManager;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\CMS\Security\UserGroupMembershipService;
use iikiti\CMS\Value\IntranetSiteConfig;
use iikiti\CMS\Web\BlockEditor\Collaboration\EditorLockAccessPolicy;
use iikiti\CMS\Web\BlockEditor\Collaboration\EditorLockManager;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\Security\Core\Authentication\Token\NullToken;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\AuthenticatedVoter;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;

/**
 * Read-only 9-step access decision tracer explaining why a user (or anonymous
 * viewer) can or cannot perform an action on a site/object.
 *
 * Strictly side-effect-free: never writes to the database and never mutates
 * `TokenStorageInterface`. `SiteRegistry` is pushed/popped cleanly inside
 * `try/finally`.
 */
final readonly class AccessDecisionExplainer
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

	/** @var array<string, class-string<DbObject>> */
	private const array OBJECT_TYPE_CLASS_MAP = [
		'page' => Page::class,
		'template' => Template::class,
		'reusableblock' => ReusableBlock::class,
		'reusable_block' => ReusableBlock::class,
		'customcontententry' => CustomContentEntry::class,
		'custom_content_entry' => CustomContentEntry::class,
		'digitalassetfolder' => DigitalAssetFolder::class,
		'digital_asset_folder' => DigitalAssetFolder::class,
		'user' => User::class,
		'usergroup' => UserGroup::class,
		'user_group' => UserGroup::class,
		'site' => Site::class,
	];

	/**
	 * @param iterable<VoterInterface> $voters
	 */
	public function __construct(
		private PermissionChecker $permissionChecker,
		private RoleRepository $roleRepository,
		private RoleHierarchyInterface $roleHierarchy,
		private DynamicRoleHierarchy $dynamicRoleHierarchy,
		private UserGroupRepository $userGroupRepository,
		private UserRepository $userRepository,
		private UserGroupMembershipService $membershipService,
		private SiteRepository $siteRepository,
		private SiteAccessPolicy $siteAccessPolicy,
		private SectionAccessManager $sectionAccessManager,
		private SectionAccessEvaluator $sectionAccessEvaluator,
		private EditorLockManager $editorLockManager,
		private EditorLockAccessPolicy $editorLockAccessPolicy,
		private EntityManagerInterface $entityManager,
		#[AutowireIterator('security.voter')]
		private iterable $voters = [],
		private ?ProfilerTimer $profilerTimer = null,
	) {
	}

	/**
	 * @return array<string, mixed>
	 */
	public function explain(User $viewer, ExplainAccessRequest $request): array
	{
		$callback = fn (): array => $this->doExplain($viewer, $request);

		return null !== $this->profilerTimer ?
			$this->profilerTimer->measure('iikiti.security.explain_access', $callback, 'security') :
			$callback();
	}

	/**
	 * @return array<string, mixed>
	 */
	private function doExplain(User $viewer, ExplainAccessRequest $request): array
	{
		$isGlobalAdmin = $this->siteAccessPolicy->isGlobalAdmin($viewer);
		$site = null;
		if ($request->siteId > 0) {
			$loadedSite = $this->siteRepository->find($request->siteId, null, null, ['filterBySite' => false]);
			if (!$loadedSite instanceof Site) {
				throw new AccessDeniedException('Site is inaccessible.');
			}
			if (!$isGlobalAdmin && !$this->siteAccessPolicy->canManageSite($viewer, $loadedSite, ['ROLE_ADMIN', 'ROLE_SYSTEM'])) {
				throw new AccessDeniedException('You do not have permission to run access explanations for this site.');
			}
			$site = $loadedSite;
		} elseif (!$isGlobalAdmin) {
			throw new AccessDeniedException('Global administrator privileges are required to explain global access decisions.');
		}

		$targetUser = null;
		if (null !== $request->userId) {
			$loadedUser = $this->userRepository->find($request->userId);
			if (!$loadedUser instanceof User) {
				if (!$isGlobalAdmin) {
					// Uniform denial avoids user-existence oracle for non-global admins.
					throw new AccessDeniedException('Target user is unavailable in your authorized site scope.');
				}
				throw new \InvalidArgumentException(sprintf('Target user #%d was not found.', $request->userId));
			}
			if (!$isGlobalAdmin && ([] === $loadedUser->getSiteRoles($request->siteId) || $this->siteAccessPolicy->isGlobalAdmin($loadedUser))) {
				throw new AccessDeniedException('Target user is unavailable in your authorized site scope.');
			}
			$targetUser = $loadedUser;
		}

		$pushedSite = false;
		if (null !== $site) {
			SiteRegistry::pushSite($site);
			$pushedSite = true;
		}

		try {
			$targetObject = $this->loadTargetObject($request->objectType, $request->objectId, $isGlobalAdmin, $request->siteId);

			return $this->runTrace($request, $targetUser, $site, $targetObject, $isGlobalAdmin);
		} finally {
			if ($pushedSite) {
				SiteRegistry::popSite();
			}
		}
	}

	/**
	 * @return array<string, mixed>
	 */
	private function runTrace(
		ExplainAccessRequest $request,
		?User $targetUser,
		?Site $site,
		?DbObject $targetObject,
		bool $isGlobalAdmin,
	): array {
		$steps = [];
		$hardDenied = false;
		$conditional = false;
		$primaryReason = '';

		$effectiveAuthState = null === $targetUser ? ExplainAccessRequest::AUTH_ANONYMOUS : $request->simulatedAuthState;
		$normalizedType = strtolower($request->objectType);

		// Step 1: Account status
		if (null === $targetUser) {
			$steps[] = $this->step(
				'account_status',
				'Authentication',
				'Account Status',
				'info',
				'Simulating anonymous visitor (no User entity).',
				['anonymous' => true],
			);
		} elseif ($targetUser->isActive()) {
			$steps[] = $this->step(
				'account_status',
				'Authentication',
				'Account Status',
				'allow',
				sprintf('Account "%s" is active.', $targetUser->getUsername() ?? '#'.$targetUser->getId()),
				['accountStatus' => $targetUser->getAccountStatus()],
			);
		} else {
			$hardDenied = true;
			$primaryReason = 'Target user account is deactivated (blocked by UserAccountChecker).';
			$steps[] = $this->step(
				'account_status',
				'Authentication',
				'Account Status',
				'deny',
				$primaryReason,
				[
					'accountStatus' => $targetUser->getAccountStatus(),
					'deactivatedAt' => $targetUser->getDeactivatedAt()?->format(\DATE_ATOM),
					'deactivationSource' => $targetUser->getDeactivationSource(),
				],
			);
		}

		// Step 2: Authentication, MFA & Sudo gates
		$mfaPrefs = $targetUser?->getMultifactorPreferences() ?? [];
		$mfaProviders = $mfaPrefs['providers'] ?? null;
		$mfaEnabled = (bool) ($mfaPrefs['enabled'] ?? (\is_array($mfaProviders) && [] !== $mfaProviders));
		if (ExplainAccessRequest::AUTH_MFA_PENDING === $effectiveAuthState) {
			$hardDenied = true;
			if ('' === $primaryReason) {
				$primaryReason = 'MFA challenge is pending; MFAVoter denies IS_AUTHENTICATED_FULLY.';
			}
			$steps[] = $this->step(
				'mfa_sudo',
				'Gates',
				'MFA & Sudo Mode Gates',
				'deny',
				'Simulated state is mfa_pending: IS_AUTHENTICATED_FULLY and API token exchange are blocked.',
				['simulatedAuthState' => $effectiveAuthState, 'mfaEnrolled' => $mfaEnabled],
			);
		} elseif (ExplainAccessRequest::AUTH_STALE_SUDO === $effectiveAuthState) {
			$isSudoAttr = AuthenticatedVoter::IS_AUTHENTICATED_RECENTLY === $request->voterAttribute;
			if ($isSudoAttr) {
				$hardDenied = true;
				if ('' === $primaryReason) {
					$primaryReason = 'Sudo Mode gate fails: simulated session lacks recent authentication (IS_AUTHENTICATED_RECENTLY).';
				}
			} else {
				$conditional = true;
			}
			$steps[] = $this->step(
				'mfa_sudo',
				'Gates',
				'MFA & Sudo Mode Gates',
				$isSudoAttr ? 'deny' : 'warn',
				'Simulated state is stale_sudo: standard access proceeds, but SudoModeGuard endpoints will return 403 reauthentication_required.',
				['simulatedAuthState' => $effectiveAuthState, 'mfaEnrolled' => $mfaEnabled],
			);
		} else {
			$steps[] = $this->step(
				'mfa_sudo',
				'Gates',
				'MFA & Sudo Mode Gates',
				'allow',
				sprintf('Auth state "%s" satisfies MFA gate%s.', $effectiveAuthState, ExplainAccessRequest::AUTH_RECENT_SUDO === $effectiveAuthState ? ' and Sudo Mode' : ''),
				['simulatedAuthState' => $effectiveAuthState, 'mfaEnrolled' => $mfaEnabled],
			);
		}

		// Step 3: Role & Hierarchy expansion
		$globalRoles = [];
		$siteRoles = [];
		$baseRoles = [];
		if (null !== $targetUser) {
			$globalRoles = array_values(UserRoleManager::convertEnumsToStrings($targetUser->getGlobalRoles()));
			$siteRoles = $request->siteId > 0 ? array_values(UserRoleManager::convertEnumsToStrings($targetUser->getSiteRoles($request->siteId))) : [];
			$defaultRoles = array_values(UserRoleManager::convertEnumsToStrings(UserRoleManager::getDefaultRoles()));
			$baseRoles = array_values(array_unique(array_merge($defaultRoles, $globalRoles, $siteRoles)));
		} else {
			$baseRoles = ['ROLE_NON_MEMBER'];
		}

		$reachableRoles = array_values(array_unique($this->roleHierarchy->getReachableRoleNames($baseRoles)));
		$wildcardMatches = [];
		foreach ($baseRoles as $roleVal) {
			$parents = $this->dynamicRoleHierarchy->getWildcardParents($roleVal);
			if ([] !== $parents) {
				$wildcardMatches[$roleVal] = $parents;
			}
		}
		$hasSystemOverride = \in_array('ROLE_SYSTEM', $reachableRoles, true);

		$steps[] = $this->step(
			'role_hierarchy',
			'Roles',
			'Role Hierarchy & Wildcards',
			$hasSystemOverride ? 'allow' : 'info',
			$hasSystemOverride ?
				'ROLE_SYSTEM override is active via role hierarchy; bypasses role/group template denials.' :
				sprintf('Expanded %d direct role(s) into %d reachable role(s).', count($baseRoles), count($reachableRoles)),
			[
				'globalRoles' => $globalRoles,
				'siteRoles' => $siteRoles,
				'baseRoles' => $baseRoles,
				'wildcardMatches' => $wildcardMatches,
				'reachableRoles' => $reachableRoles,
				'hasSystemOverride' => $hasSystemOverride,
			],
		);

		// Step 4: Role entity permission templates (batch-loaded to avoid N+1)
		$matchedRoles = [];
		$roleTrace = [];
		$rolesByValue = [];
		if ([] !== $reachableRoles) {
			/** @var list<Role> $roleEntities */
			$roleEntities = $this->roleRepository->findBy(['value' => $reachableRoles]);
			foreach ($roleEntities as $entity) {
				$rolesByValue[$entity->getValue()] = $entity;
			}
		}

		foreach ($reachableRoles as $roleValue) {
			$roleEntity = $rolesByValue[$roleValue] ?? null;
			if (null === $roleEntity) {
				$roleTrace[] = ['role' => $roleValue, 'entityFound' => false, 'granted' => false, 'source' => null];
				continue;
			}
			$granted = $roleEntity->can($request->objectType, $request->action);
			$source = null;
			if ($granted) {
				$defaultPerms = $roleEntity->getDefaultPermissions();
				$customPerms = $roleEntity->getCustomPermissions();
				$inDefault = (isset($defaultPerms['*']) && \in_array('*', $defaultPerms['*'], true)) ||
					(isset($defaultPerms[$normalizedType]) && (\in_array('*', $defaultPerms[$normalizedType], true) || \in_array($request->action, $defaultPerms[$normalizedType], true)));
				$inCustom = (isset($customPerms['*']) && \in_array('*', $customPerms['*'], true)) ||
					(isset($customPerms[$normalizedType]) && (\in_array('*', $customPerms[$normalizedType], true) || \in_array($request->action, $customPerms[$normalizedType], true)));
				$source = $inDefault ? 'default' : ($inCustom ? 'custom' : 'wildcard');
				$matchedRoles[] = sprintf('%s (%s)', $roleValue, $source);
			}
			$roleTrace[] = ['role' => $roleValue, 'entityFound' => true, 'granted' => $granted, 'source' => $source];
		}

		$roleGranted = $hasSystemOverride || [] !== $matchedRoles;
		$steps[] = $this->step(
			'role_permissions',
			'Roles',
			'Role Permission Templates',
			$roleGranted ? 'allow' : 'neutral',
			$hasSystemOverride ?
				'Granted by ROLE_SYSTEM override.' :
				($roleGranted ?
					sprintf('Granted by role template(s): %s.', implode(', ', $matchedRoles)) :
					sprintf('No reachable role grants "%s:%s".', $normalizedType, $request->action)),
			['roles' => $roleTrace],
		);

		// Step 5: UserGroup ACL inheritance (filter other-site groups for non-global admins)
		$groupTrace = [];
		$groupGranted = false;
		$targetObjectId = $targetObject?->getId();
		$targetObjectSiteId = null !== $targetObject ? (int) $targetObject->getSiteId() : null;

		if (null !== $targetUser && null !== $targetUser->getId()) {
			$memberships = $this->membershipService->getMembershipsWithSourcesForUser((int) $targetUser->getId());
			$groupIds = array_map(static fn (array $m): int => $m['groupId'], $memberships);
			$sourcesByGroup = [];
			foreach ($memberships as $m) {
				$sourcesByGroup[$m['groupId']] = $m['sources'];
			}

			if ([] !== $groupIds) {
				/** @var list<UserGroup> $groups */
				$groups = $this->userGroupRepository->findBy(['id' => $groupIds], null, null, null, ['filterBySite' => false]);
				foreach ($groups as $group) {
					$gid = (int) ($group->getId() ?? 0);
					$gSiteId = (int) $group->getSiteId();
					if (!$isGlobalAdmin && $gSiteId > 0 && $gSiteId !== $request->siteId) {
						continue;
					}

					$blockedReason = null;
					$granted = false;

					if ($gSiteId > 0) {
						if ($gSiteId !== $request->siteId) {
							$blockedReason = sprintf('Site-scoped group belongs to site #%d (current context is site #%d).', $gSiteId, $request->siteId);
						} elseif (\in_array($normalizedType, self::GLOBAL_PROTECTED_OBJECT_TYPES, true)) {
							$blockedReason = sprintf('Site-scoped group cannot grant permissions on global-protected object type "%s".', $normalizedType);
						} elseif (null !== $targetObjectSiteId && $targetObjectSiteId !== $gSiteId) {
							$blockedReason = sprintf('Site-scoped group (#%d) does not match target object site (#%d).', $gSiteId, $targetObjectSiteId);
						}
					}

					if (null === $blockedReason) {
						$granted = $group->can($request->objectType, $request->action, null !== $targetObjectId ? (string) $targetObjectId : null);
						if ($granted) {
							$groupGranted = true;
						}
					}

					$groupTrace[] = [
						'groupId' => $gid,
						'name' => $group->getName(),
						'label' => $group->getLabel(),
						'siteId' => $gSiteId,
						'sources' => $sourcesByGroup[$gid] ?? [],
						'granted' => $granted,
						'blockedReason' => $blockedReason,
					];
				}
			}
		}

		$steps[] = $this->step(
			'group_acls',
			'ACL',
			'UserGroup ACL Overrides',
			$groupGranted ? 'allow' : 'neutral',
			$groupGranted ?
				'Granted by one or more UserGroup ACL rules.' :
				([] === $groupTrace ? 'User has no effective group memberships.' : 'No UserGroup ACL rule grants this permission.'),
			['groups' => $groupTrace],
		);

		$rbacAllows = $hasSystemOverride || $roleGranted || $groupGranted;

		// Step 6: ContentAccessPolicy
		$contextType = $this->resolveContentContextType($normalizedType);
		if (null !== $contextType && null !== $targetUser) {
			$policy = new ContentAccessPolicy($this->permissionChecker, $this->siteAccessPolicy);
			$policyAllows = null !== $targetObject ?
				$policy->canAccessTarget($targetUser, $contextType, $request->action, $targetObject) :
				$policy->canAccessContext($targetUser, $contextType, $request->action);

			$policySummary = $policyAllows ?
				sprintf('ContentAccessPolicy allows "%s" on %s context.', $request->action, $contextType) :
				sprintf('ContentAccessPolicy denies "%s" on %s context (site isolation, global site_id=0 guard, or missing RBAC/ACL).', $request->action, $contextType);

			$steps[] = $this->step(
				'content_policy',
				'Policy',
				'Content & Site Isolation Policy',
				$policyAllows ? 'allow' : 'deny',
				$policySummary,
				[
					'contextType' => $contextType,
					'targetSiteId' => $targetObjectSiteId,
					'currentSiteId' => $request->siteId,
					'allowed' => $policyAllows,
				],
			);
			if (!$policyAllows && '' === $primaryReason) {
				$primaryReason = $policySummary;
			}
			$rbacAllows = $policyAllows;
		} else {
			$steps[] = $this->step(
				'content_policy',
				'Policy',
				'Content & Site Isolation Policy',
				'neutral',
				'Not applicable to this object type or anonymous viewer.',
				['contextType' => $contextType],
			);
		}

		// Step 7: Intranet & Section Access inheritance
		$sectionAllows = true;
		$intranetConfig = IntranetSiteConfig::fromSite($site);
		if (null !== $targetObject && ($targetObject instanceof Page || $targetObject instanceof DigitalAssetFolder || $targetObject instanceof AbstractDigitalAsset)) {
			$policyInfo = $this->sectionAccessManager->getPolicyForObject($targetObject, $site);
			$decision = $this->sectionAccessEvaluator->evaluate($targetUser, $targetObject, $site);
			$sectionAllows = SectionAccessDecision::ALLOW === $decision;
			$steps[] = $this->step(
				'section_access',
				'Intranet',
				'Intranet & Section Inheritance',
				$sectionAllows ? 'allow' : 'deny',
				sprintf('Effective mode "%s" yielded decision %s.', $policyInfo['effectiveMode'], $decision->name),
				[
					'intranetMode' => $intranetConfig->isIntranetMode(),
					'siteDefaultAccessMode' => $intranetConfig->defaultAccessMode,
					'policy' => $policyInfo,
					'decision' => $decision->name,
				],
			);
			if (!$sectionAllows && 'read' === $request->action && '' === $primaryReason) {
				$primaryReason = sprintf('Section access rule ("%s") returned %s.', $policyInfo['effectiveMode'], $decision->name);
			}
		} else {
			$decision = $this->sectionAccessEvaluator->evaluateSiteDefault($targetUser, $site);
			$sectionAllows = SectionAccessDecision::ALLOW === $decision;
			$steps[] = $this->step(
				'section_access',
				'Intranet',
				'Intranet & Section Inheritance',
				$sectionAllows ? 'allow' : 'deny',
				sprintf('Site default mode "%s" yielded %s.', $intranetConfig->defaultAccessMode, $decision->name),
				[
					'intranetMode' => $intranetConfig->isIntranetMode(),
					'siteDefaultAccessMode' => $intranetConfig->defaultAccessMode,
					'decision' => $decision->name,
				],
			);
			if (!$sectionAllows && 'read' === $request->action && '' === $primaryReason) {
				$primaryReason = sprintf('Site default access mode ("%s") returned %s.', $intranetConfig->defaultAccessMode, $decision->name);
			}
		}

		// Step 8: Active Editor Locks (read-only)
		$isMutating = \in_array($request->action, ['write', 'edit', 'publish', 'delete'], true);
		$lockContextType = match ($normalizedType) {
			'page' => 'object',
			'template' => 'template',
			'reusableblock', 'reusable_block' => 'reusable_block',
			'customcontententry', 'custom_content_entry' => 'object',
			default => null,
		};

		if ($isMutating && null !== $lockContextType && null !== $targetObject && null !== $targetObject->getId()) {
			$lockSiteId = $targetObjectSiteId > 0 ? $targetObjectSiteId : $request->siteId;
			$activeLocks = $this->editorLockManager->findActiveLocksForTarget(
				$lockSiteId,
				$lockContextType,
				(int) $targetObject->getId(),
			);
			if ([] === $activeLocks) {
				$steps[] = $this->step(
					'editor_locks',
					'Locks',
					'Exclusive Editor Locks',
					'allow',
					'No active exclusive editor locks on this target.',
					['locks' => []],
				);
			} else {
				$lockDetails = [];
				$blockedByLock = false;
				foreach ($activeLocks as $lock) {
					$canTakeover = null !== $targetUser && $this->editorLockAccessPolicy->canTakeover($targetUser, $contextType ?? $lockContextType, $targetObject, $lock['userId']);
					$isOwner = null !== $targetUser && (int) ($targetUser->getId() ?? 0) === $lock['userId'];
					if (!$isOwner && !$canTakeover) {
						$blockedByLock = true;
					}
					$lockDetails[] = array_merge($lock, ['heldByTargetUser' => $isOwner, 'canTakeover' => $canTakeover]);
				}
				if ($blockedByLock) {
					$conditional = true;
				}
				$steps[] = $this->step(
					'editor_locks',
					'Locks',
					'Exclusive Editor Locks',
					$blockedByLock ? 'warn' : 'allow',
					$blockedByLock ?
						'Target has an active exclusive lock held by another user and target user cannot force takeover.' :
						'Active lock exists, but target user owns the lock or can force takeover.',
					['locks' => $lockDetails],
				);
			}
		} else {
			$steps[] = $this->step(
				'editor_locks',
				'Locks',
				'Exclusive Editor Locks',
				'neutral',
				$isMutating ? 'No persisted lockable target selected.' : 'Read-only action; exclusive editor locks do not block.',
				['locks' => []],
			);
		}

		// Step 9: Symfony Security Voters trace (unanimous, allow_if_all_abstain: false)
		$voterAttribute = $request->voterAttribute ?? (null !== $targetUser ? 'IS_AUTHENTICATED_FULLY' : 'PUBLIC_ACCESS');
		$token = $this->buildEphemeralToken($targetUser, $baseRoles, $effectiveAuthState);
		$voterResults = [];
		$grantedCount = 0;
		$deniedCount = 0;

		foreach ($this->voters as $voter) {
			$vote = new Vote();
			try {
				$result = $voter->vote($token, $targetObject, [$voterAttribute], $vote);
				$resultLabel = match ($result) {
					VoterInterface::ACCESS_GRANTED => 'GRANTED',
					VoterInterface::ACCESS_DENIED => 'DENIED',
					default => 'ABSTAIN',
				};
				if (VoterInterface::ACCESS_GRANTED === $result) {
					++$grantedCount;
				} elseif (VoterInterface::ACCESS_DENIED === $result) {
					++$deniedCount;
				}
				$voterResults[] = [
					'voter' => $voter::class,
					'vote' => $resultLabel,
					'reasons' => $vote->reasons,
					'error' => null,
				];
			} catch (\Throwable $e) {
				$voterResults[] = [
					'voter' => $voter::class,
					'vote' => 'ERROR',
					'reasons' => [],
					'error' => $e->getMessage(),
				];
			}
		}

		$voterVerdict = (0 === $deniedCount && $grantedCount > 0);
		$steps[] = $this->step(
			'symfony_voters',
			'Voters',
			'Symfony Security Voters (unanimous)',
			$voterVerdict ? 'allow' : ($deniedCount > 0 ? 'deny' : 'neutral'),
			sprintf(
				'Attribute "%s": %d granted, %d denied, %d abstained (strategy: unanimous, allow_if_all_abstain: false).',
				$voterAttribute,
				$grantedCount,
				$deniedCount,
				count($voterResults) - $grantedCount - $deniedCount,
			),
			['attribute' => $voterAttribute, 'voters' => $voterResults],
		);

		$finalAllow = !$hardDenied && $rbacAllows && ('read' === $request->action ? $sectionAllows : true);
		if (null !== $request->voterAttribute && !$voterVerdict) {
			$finalAllow = false;
			if ('' === $primaryReason) {
				$primaryReason = sprintf('Symfony Security Voters denied attribute "%s".', $request->voterAttribute);
			}
		}
		if ('' === $primaryReason) {
			$primaryReason = $finalAllow ?
				sprintf('Allowed: user satisfies role/ACL checks%s.', $conditional ? ' (with advisory warnings)' : '') :
				sprintf('Denied: neither role templates nor UserGroup ACLs grant "%s:%s".', $normalizedType, $request->action);
		}

		return [
			'verdict' => $finalAllow ? ($conditional ? 'conditional' : 'allow') : 'deny',
			'primaryReason' => $primaryReason,
			'targetSummary' => [
				'userId' => $targetUser?->getId(),
				'username' => $targetUser?->getUsername() ?? 'anonymous',
				'siteId' => $request->siteId,
				'siteName' => null !== $site ? $this->resolveSiteLabel($site, $request->siteId) : 'Global (All Sites)',
				'objectType' => $request->objectType,
				'objectId' => $targetObject?->getId(),
				'action' => $request->action,
				'voterAttribute' => $voterAttribute,
				'simulatedAuthState' => $effectiveAuthState,
			],
			'steps' => $steps,
		];
	}

	/**
	 * @param list<string> $baseRoles
	 */
	private function buildEphemeralToken(?User $user, array $baseRoles, string $authState): TokenInterface
	{
		if (null === $user || ExplainAccessRequest::AUTH_ANONYMOUS === $authState) {
			return new NullToken();
		}

		if (ExplainAccessRequest::AUTH_MFA_PENDING === $authState) {
			$associated = new PostAuthenticationToken($user, 'main', $baseRoles);
			$proxy = new AuthenticationToken($baseRoles);
			$proxy->setAssociatedToken($associated);

			return $proxy;
		}

		$token = new PostAuthenticationToken($user, 'main', $baseRoles);
		if (ExplainAccessRequest::AUTH_RECENT_SUDO === $authState) {
			$token->setAuthenticationProofs(['pwd' => time()]);
		}

		return $token;
	}

	private function resolveSiteLabel(Site $site, int $siteId): string
	{
		$name = $site->getProperties()->get('name')?->getValue() ?? $site->getProperties()->get(Site::DOMAIN_PROPERTY_KEY)?->getValue();

		return \is_string($name) && '' !== trim($name) ? $name : sprintf('Site #%d', $siteId);
	}

	private function loadTargetObject(string $objectType, ?int $objectId, bool $isGlobalAdmin, int $siteId): ?DbObject
	{
		if (null === $objectId || $objectId <= 0) {
			return null;
		}
		$class = self::OBJECT_TYPE_CLASS_MAP[strtolower($objectType)] ?? null;
		if (null === $class) {
			return null;
		}
		$repo = $this->entityManager->getRepository($class);
		$entity = $repo->find($objectId, null, null, ['filterBySite' => false]);

		if (!$entity instanceof DbObject) {
			if (!$isGlobalAdmin) {
				// Uniform denial prevents object-existence oracles for non-global admins.
				throw new AccessDeniedException('Target object is unavailable in your authorized site scope.');
			}

			return null;
		}

		if (!$isGlobalAdmin) {
			$entitySiteId = (int) $entity->getSiteId();
			if ($entitySiteId > 0 && $entitySiteId !== $siteId) {
				throw new AccessDeniedException('Target object is unavailable in your authorized site scope.');
			}
			if ($entity instanceof Site && (int) $entity->getId() !== $siteId) {
				throw new AccessDeniedException('Target object is unavailable in your authorized site scope.');
			}
			if ($entity instanceof User && ([] === $entity->getSiteRoles($siteId) || $this->siteAccessPolicy->isGlobalAdmin($entity))) {
				throw new AccessDeniedException('Target object is unavailable in your authorized site scope.');
			}
			if ($entity instanceof DigitalAssetFolder) {
				$accessSites = $entity->getAccessSites();
				if ($accessSites->count() > 0) {
					$allowed = false;
					foreach ($accessSites as $accessSite) {
						if ((int) ($accessSite->getId() ?? 0) === $siteId) {
							$allowed = true;
							break;
						}
					}
					if (!$allowed) {
						throw new AccessDeniedException('Target object is unavailable in your authorized site scope.');
					}
				}
			}
		}

		return $entity;
	}

	private function resolveContentContextType(string $normalizedType): ?string
	{
		return match ($normalizedType) {
			'page' => 'page',
			'template' => 'template',
			'reusableblock', 'reusable_block' => 'reusable_block',
			'customcontententry', 'custom_content_entry' => 'object',
			default => null,
		};
	}

	/**
	 * @param array<string, mixed> $details
	 *
	 * @return array{id: string, category: string, title: string, status: string, summary: string, details: array<string, mixed>}
	 */
	private function step(string $id, string $category, string $title, string $status, string $summary, array $details): array
	{
		return [
			'id' => $id,
			'category' => $category,
			'title' => $title,
			'status' => $status,
			'summary' => $summary,
			'details' => $details,
		];
	}
}
