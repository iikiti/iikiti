<?php

declare(strict_types=1);

namespace iikiti\Extension\SsoOidc\Service;

use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Entity\Object\UserGroup;
use iikiti\CMS\Repository\Object\UserGroupRepository;
use iikiti\CMS\Security\UserGroupMembershipService;
use iikiti\Extension\SsoOidc\Dto\SsoAssertion;
use iikiti\Extension\SsoOidc\Entity\SsoProvider;

/**
 * Reconciles IdP group claims onto CMS {@see UserGroup} memberships via
 * {@see UserGroupMembershipService}, adding/removing ONLY memberships owned by
 * this SSO provider while preserving manual memberships and enforcing
 * site-scope and privilege-escalation guardrails.
 */
class SsoGroupSynchronizer
{
	public function __construct(
		private readonly UserGroupRepository $userGroups,
		private readonly UserGroupMembershipService $memberships,
		private readonly ?AuditRecorder $auditRecorder = null,
	) {
	}

	/**
	 * @return array{added: list<int>, removed: list<int>}
	 */
	public function synchronize(SsoProvider $provider, User $user, SsoAssertion $assertion): array
	{
		$providerId = $provider->getId();
		$userId = $user->getId();
		if (null === $providerId || null === $userId) {
			return ['added' => [], 'removed' => []];
		}

		$desiredIds = $this->computeDesiredGroupIds($provider, $assertion);
		$result = $this->memberships->reconcileProviderMemberships($providerId, (int) $userId, $desiredIds);

		if ([] !== $result['added'] || [] !== $result['removed']) {
			$this->auditRecorder?->record(
				sprintf('Synchronized SSO groups for user #%d from provider #%d', (int) $userId, $providerId),
				'sso_groups_synced',
				'User',
				$userId,
				details: [
					'provider_id' => $providerId,
					'added_group_ids' => $result['added'],
					'removed_group_ids' => $result['removed'],
				],
				siteId: $provider->getSiteId() > 0 ? $provider->getSiteId() : null,
			);
		}

		return $result;
	}

	/**
	 * @return list<int>
	 */
	public function computeDesiredGroupIds(SsoProvider $provider, SsoAssertion $assertion): array
	{
		$candidateIds = $provider->getDefaultGroupIds();

		foreach ($provider->getGroupMappings() as $mapping) {
			$idpGroup = $mapping['idpGroup'];
			$targetGroupId = $mapping['targetGroupId'];
			if ('' === $idpGroup || $targetGroupId <= 0) {
				continue;
			}
			if (\in_array($idpGroup, $assertion->groups, true)) {
				$candidateIds[] = $targetGroupId;
			}
		}

		$candidateIds = array_values(array_unique(array_filter($candidateIds, static fn (int $id): bool => $id > 0)));
		if ([] === $candidateIds) {
			return [];
		}

		$groups = $this->userGroups->findBy(['id' => $candidateIds], null, null, null, ['filterBySite' => false]);
		$allowed = [];
		foreach ($groups as $group) {
			if (null !== $group->getId() && $this->isGroupAllowedForProvider($provider, $group)) {
				$allowed[] = (int) $group->getId();
			}
		}
		sort($allowed);

		return $allowed;
	}

	public function isGroupAllowedForProvider(SsoProvider $provider, UserGroup $group): bool
	{
		// Site-scoped providers can only assign users into groups belonging to the same site.
		if ($provider->getSiteId() > 0 && (int) $group->getSiteId() !== $provider->getSiteId()) {
			return false;
		}

		// Refuse system groups or ACL-bearing groups unless global provider with allowPrivilegedRoleMapping.
		if ($group->isSystem() || [] !== $group->getPermissions()) {
			return 0 === $provider->getSiteId() && $provider->isAllowPrivilegedRoleMapping();
		}

		return true;
	}
}
