<?php

declare(strict_types=1);

namespace iikiti\Extension\SsoOidc\Service;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Security\ManagedRoleReconciler;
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
	private readonly ManagedRoleReconciler $reconciler;

	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly ?AuditRecorder $auditRecorder = null,
		?ManagedRoleReconciler $reconciler = null,
	) {
		$this->reconciler = $reconciler ?? new ManagedRoleReconciler();
	}

	/**
	 * @return array<int, list<string>> Desired managed roles keyed by siteId (0 = global)
	 */
	public function synchronize(SsoProvider $provider, SsoUserIdentity $identity, User $user, SsoAssertion $assertion, int $activeSiteId): array
	{
		$desiredByScope = $this->computeDesiredRoles($provider, $assertion, $activeSiteId);

		$scopesToReconcile = array_values(array_unique(array_merge(
			array_keys($desiredByScope),
			$provider->getSiteId() > 0 ? [$provider->getSiteId()] : [0, $activeSiteId],
		)));

		$previousByScope = [];
		foreach ($scopesToReconcile as $scopeSiteId) {
			$previousByScope[$scopeSiteId] = $identity->getManagedRolesForScope($scopeSiteId);
		}

		$result = $this->reconciler->reconcile(
			$user,
			$provider->getSiteId(),
			$desiredByScope,
			$previousByScope,
			$scopesToReconcile,
		);

		foreach ($result['managed'] as $scopeSiteId => $managedRoles) {
			$identity->setManagedRolesForScope($scopeSiteId, $managedRoles);
		}

		if ($result['changed']) {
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
		return $this->reconciler->isRoleAllowed(
			$role,
			$scopeSiteId,
			$provider->getSiteId(),
			$provider->isAllowPrivilegedRoleMapping(),
		);
	}
}
