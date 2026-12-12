<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Security;

use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Entity\ObjectProperty;
use iikiti\CMS\Security\ManagedRoleReconciler;
use PHPUnit\Framework\TestCase;

final class ManagedRoleReconcilerTest extends TestCase
{
	public function testRejectsFabricatedWildcardRoles(): void
	{
		$reconciler = new ManagedRoleReconciler();

		self::assertFalse($reconciler->isKnownRole('ROLE_PLUGIN_FAKE'));
		self::assertFalse($reconciler->isRoleAllowed('ROLE_PLUGIN_FAKE', 5, 5, false));
		self::assertTrue($reconciler->isRoleAllowed('ROLE_EDITOR', 5, 5, false));
	}

	public function testEnforcesSiteScopeAndPrivilegedRoleGuardrails(): void
	{
		$reconciler = new ManagedRoleReconciler();

		// Site-scoped source cannot write global (0) or another site (6).
		self::assertFalse($reconciler->isRoleAllowed('ROLE_EDITOR', 0, 5, false));
		self::assertFalse($reconciler->isRoleAllowed('ROLE_EDITOR', 6, 5, false));
		// Privileged roles require global source + explicit flag.
		self::assertFalse($reconciler->isRoleAllowed('ROLE_SUPER_ADMIN', 0, 0, false));
		self::assertTrue($reconciler->isRoleAllowed('ROLE_SUPER_ADMIN', 0, 0, true));
		self::assertFalse($reconciler->isRoleAllowed('ROLE_SUPER_ADMIN', 5, 5, true));
	}

	public function testReconcilePreservesManualAndOtherSourceClaimedRoles(): void
	{
		$user = new User();
		$prop = new ObjectProperty();
		$prop->setName('roles');
		$prop->setValue([5 => ['ROLE_AUTHOR', 'ROLE_EDITOR', 'ROLE_MANAGER']]);
		$prop->setObject($user);
		$user->getProperties()->set('roles', $prop);

		$reconciler = new ManagedRoleReconciler();
		$result = $reconciler->reconcile(
			user: $user,
			sourceSiteId: 5,
			desiredByScope: [5 => []],
			previousManagedByScope: [5 => ['ROLE_EDITOR', 'ROLE_MANAGER']],
			scopesToReconcile: [5],
			otherClaimedByScope: [5 => ['ROLE_EDITOR']], // still claimed by SSO
		);

		self::assertTrue($result['changed']);
		self::assertSame([5 => ['ROLE_MANAGER']], $result['removed']);
		// ROLE_AUTHOR (manual) and ROLE_EDITOR (claimed by SSO) are preserved.
		self::assertSame([5 => ['ROLE_AUTHOR', 'ROLE_EDITOR']], $user->getProperties()->get('roles')?->getValue());
	}
}
