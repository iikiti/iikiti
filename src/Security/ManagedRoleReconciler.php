<?php

declare(strict_types=1);

namespace iikiti\CMS\Security;

use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Entity\ObjectProperty;
use iikiti\CMS\Enum\UserRoleEnum;
use iikiti\CMS\Manager\UserRoleManager;

/**
 * Shared, scope-safe managed-role reconciler used by SSO and SCIM provisioning.
 *
 * Adds/removes ONLY roles owned by the calling source while preserving manual
 * grants and roles still claimed by other sources (SSO or other SCIM clients).
 * Never calls EntityManager::flush() — callers own the surrounding transaction.
 */
class ManagedRoleReconciler
{
	/** @var list<string> */
	public const array PRIVILEGED_ROLES = ['ROLE_SUPER_ADMIN', 'ROLE_SYSTEM'];

	public function __construct()
	{
	}

	/**
	 * Shared policy check for whether a provisioning source in $sourceSiteId
	 * (0 = global, >0 = site-scoped) may assign $role in $scopeSiteId.
	 */
	public function isRoleAllowed(
		string $role,
		int $scopeSiteId,
		int $sourceSiteId,
		bool $allowPrivilegedRoleMapping,
	): bool {
		if (!$this->isKnownRole($role)) {
			return false;
		}
		if ($sourceSiteId > 0 && $scopeSiteId !== $sourceSiteId) {
			return false;
		}
		if (\in_array($role, self::PRIVILEGED_ROLES, true)) {
			return 0 === $sourceSiteId && $allowPrivilegedRoleMapping;
		}

		return true;
	}

	public function isKnownRole(string $role): bool
	{
		if (null !== UserRoleEnum::tryFrom($role)) {
			return true;
		}

		return \array_key_exists($role, UserRoleManager::getAllRoles());
	}

	/**
	 * Reconciles managed roles onto $user without flushing.
	 *
	 * @param array<int, list<string>> $desiredByScope
	 * @param array<int, list<string>> $previousManagedByScope
	 * @param list<int>                $scopesToReconcile
	 * @param array<int, list<string>> $otherClaimedByScope    roles still claimed by other SSO/SCIM sources
	 *
	 * @return array{
	 *     changed: bool,
	 *     added: array<int, list<string>>,
	 *     removed: array<int, list<string>>,
	 *     managed: array<int, list<string>>
	 * }
	 */
	public function reconcile(
		User $user,
		int $sourceSiteId,
		array $desiredByScope,
		array $previousManagedByScope,
		array $scopesToReconcile,
		array $otherClaimedByScope = [],
	): array {
		$rolesProp = $user->getProperties()->get('roles');
		/** @var array<int|string, list<string>> $allRoles */
		$allRoles = \is_array($rolesProp?->getValue()) ? $rolesProp->getValue() : [];

		$changed = false;
		$added = [];
		$removed = [];
		$managed = [];

		foreach (array_values(array_unique($scopesToReconcile)) as $scopeSiteId) {
			if ($scopeSiteId < 0) {
				continue;
			}
			// Site-scoped sources can never mutate global (0) or other sites' roles.
			if ($sourceSiteId > 0 && $scopeSiteId !== $sourceSiteId) {
				continue;
			}

			$desired = array_values(array_unique($desiredByScope[$scopeSiteId] ?? []));
			sort($desired);

			$previousManaged = $previousManagedByScope[$scopeSiteId] ?? [];
			$otherClaimed = $otherClaimedByScope[$scopeSiteId] ?? [];

			$current = \is_array($allRoles[$scopeSiteId] ?? null) ?
				array_values(array_filter($allRoles[$scopeSiteId], 'is_string')) :
				[];

			$toRemoveCandidates = array_diff($previousManaged, $desired);
			// Preserve roles still claimed by another provisioning source.
			$toRemove = array_values(array_diff($toRemoveCandidates, $otherClaimed));
			$kept = array_values(array_diff($current, $toRemove));
			$updated = array_values(array_unique(array_merge($kept, $desired)));
			sort($updated);

			$sortedCurrent = $current;
			sort($sortedCurrent);

			$actuallyAdded = array_values(array_diff($updated, $sortedCurrent));
			$actuallyRemoved = array_values(array_diff($sortedCurrent, $updated));

			if ([] !== $actuallyAdded) {
				$added[$scopeSiteId] = $actuallyAdded;
			}
			if ([] !== $actuallyRemoved) {
				$removed[$scopeSiteId] = $actuallyRemoved;
			}
			if ($updated !== $sortedCurrent) {
				$allRoles[$scopeSiteId] = $updated;
				$changed = true;
			}

			$managed[$scopeSiteId] = $desired;
		}

		if ($changed) {
			if (!$rolesProp instanceof ObjectProperty) {
				$rolesProp = new ObjectProperty();
				$rolesProp->setName('roles');
				$rolesProp->setObject($user);
				$user->getProperties()->set('roles', $rolesProp);
			}
			$rolesProp->setValue($allRoles);
		}

		return [
			'changed' => $changed,
			'added' => $added,
			'removed' => $removed,
			'managed' => $managed,
		];
	}
}
