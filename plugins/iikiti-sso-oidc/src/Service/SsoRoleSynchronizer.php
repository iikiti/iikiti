<?php

declare(strict_types=1);

namespace iikiti\Extension\SsoOidc\Service;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Entity\ObjectProperty;
use iikiti\CMS\Enum\UserRoleEnum;
use iikiti\Extension\SsoOidc\Dto\SsoAssertion;
use iikiti\Extension\SsoOidc\Entity\SsoProvider;
use iikiti\Extension\SsoOidc\Entity\SsoUserIdentity;

/**
 * Reconciles IdP group-to-role mappings onto a CMS {@see User}, adding and
 * removing ONLY roles managed by this SSO provider while preserving manually
 * assigned roles and enforcing privilege-escalation guardrails.
 */
class SsoRoleSynchronizer
{
	/** @var list<string> */
	private const array PRIVILEGED_ROLES = ['ROLE_SYSTEM', 'ROLE_SUPER_ADMIN'];

	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly ?AuditRecorder $auditRecorder = null,
	) {
	}

	/**
	 * @return array<int, list<string>> Desired managed roles keyed by siteId (0 = global)
	 */
	public function synchronize(SsoProvider $provider, SsoUserIdentity $identity, User $user, SsoAssertion $assertion, int $activeSiteId): array
	{
		$desiredByScope = $this->computeDesiredRoles($provider, $assertion, $activeSiteId);

		$rolesProp = $user->getProperties()->get('roles');
		/** @var array<int|string, list<string>> $allRoles */
		$allRoles = \is_array($rolesProp?->getValue()) ? $rolesProp->getValue() : [];

		$changed = false;
		$scopesToReconcile = array_values(array_unique(array_merge(
			array_keys($desiredByScope),
			$provider->getSiteId() > 0 ? [$provider->getSiteId()] : [0, $activeSiteId],
		)));

		foreach ($scopesToReconcile as $scopeSiteId) {
			if ($scopeSiteId < 0) {
				continue;
			}
			// Site-scoped providers can never mutate global (0) roles.
			if ($provider->getSiteId() > 0 && 0 === $scopeSiteId) {
				continue;
			}

			$desired = $desiredByScope[$scopeSiteId] ?? [];
			$previousManaged = $identity->getManagedRolesForScope($scopeSiteId);
			$current = \is_array($allRoles[$scopeSiteId] ?? null) ?
				array_values(array_filter($allRoles[$scopeSiteId], 'is_string')) :
				[];

			$toRemove = array_diff($previousManaged, $desired);
			$kept = array_values(array_diff($current, $toRemove));
			$updated = array_values(array_unique(array_merge($kept, $desired)));
			sort($updated);

			$sortedCurrent = $current;
			sort($sortedCurrent);
			if ($updated !== $sortedCurrent) {
				$allRoles[$scopeSiteId] = $updated;
				$changed = true;
			}

			$identity->setManagedRolesForScope($scopeSiteId, $desired);
		}

		if ($changed) {
			if (!$rolesProp instanceof ObjectProperty) {
				$rolesProp = new ObjectProperty();
				$rolesProp->setName('roles');
				$rolesProp->setObject($user);
				$user->getProperties()->set('roles', $rolesProp);
			}
			$rolesProp->setValue($allRoles);
			$this->auditRecorder?->record(
				sprintf('Synchronized SSO roles for user #%d', (int) $user->getId()),
				'sso_roles_synced',
				'sso_user_identity',
				$identity->getId(),
				details: [
					'provider_id' => $provider->getId(),
					'user_id' => $user->getId(),
					'managed_roles' => $desiredByScope,
				],
				siteId: $provider->getSiteId() > 0 ? $provider->getSiteId() : null,
			);
		}

		$this->entityManager->flush();

		return $desiredByScope;
	}

	/**
	 * @return array<int, list<string>>
	 */
	public function computeDesiredRoles(SsoProvider $provider, SsoAssertion $assertion, int $activeSiteId): array
	{
		$siteScope = $provider->getSiteId() > 0 ? $provider->getSiteId() : ($activeSiteId > 0 ? $activeSiteId : null);
		$desired = [];

		if (null !== $siteScope) {
			foreach ($provider->getDefaultRoles() as $role) {
				if ($this->isRoleAllowed($provider, $role, $siteScope)) {
					$desired[$siteScope][] = $role;
				}
			}
		}

		foreach ($provider->getRoleMappings() as $mapping) {
			$idpGroup = $mapping['idpGroup'];
			$targetRole = $mapping['targetRole'];
			$scope = $mapping['scope'] ?? 'site';

			if ('' === $idpGroup || '' === $targetRole || !\in_array($idpGroup, $assertion->groups, true)) {
				continue;
			}

			if ('global' === $scope) {
				$scopeSiteId = 0;
			} elseif (null !== $siteScope) {
				$scopeSiteId = $siteScope;
			} else {
				// Never promote a site-scoped mapping to global (0) when no active site is resolved.
				continue;
			}

			if ($this->isRoleAllowed($provider, $targetRole, $scopeSiteId)) {
				$desired[$scopeSiteId][] = $targetRole;
			}
		}

		foreach ($desired as $scopeSiteId => $roles) {
			$unique = array_values(array_unique($roles));
			sort($unique);
			$desired[$scopeSiteId] = $unique;
		}

		return $desired;
	}

	private function isRoleAllowed(SsoProvider $provider, string $role, int $scopeSiteId): bool
	{
		if (null === UserRoleEnum::tryFrom($role)) {
			return false;
		}
		if ($provider->getSiteId() > 0 && 0 === $scopeSiteId) {
			return false;
		}
		if (\in_array($role, self::PRIVILEGED_ROLES, true)) {
			return 0 === $provider->getSiteId() && $provider->isAllowPrivilegedRoleMapping();
		}

		return true;
	}
}
