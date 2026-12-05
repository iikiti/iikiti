<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin\SsoOidc;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Entity\ObjectProperty;
use iikiti\Extension\SsoOidc\Dto\SsoAssertion;
use iikiti\Extension\SsoOidc\Entity\SsoProvider;
use iikiti\Extension\SsoOidc\Entity\SsoUserIdentity;
use iikiti\Extension\SsoOidc\Service\SsoRoleSynchronizer;
use PHPUnit\Framework\TestCase;

final class SsoRoleSynchronizerTest extends TestCase
{
	public function testReconcilesManagedRolesWhilePreservingManualRolesAndBlockingEscalation(): void
	{
		$em = self::createStub(EntityManagerInterface::class);
		$sync = new SsoRoleSynchronizer($em);

		$provider = new SsoProvider(siteId: 5, slug: 'corp-okta', name: 'Corp Okta', protocol: SsoProvider::PROTOCOL_OIDC);
		$provider->setRoleMappings([
			['idpGroup' => 'editors', 'targetRole' => 'ROLE_EDITOR', 'scope' => 'site'],
			['idpGroup' => 'authors', 'targetRole' => 'ROLE_AUTHOR', 'scope' => 'site'],
			['idpGroup' => 'global-admins', 'targetRole' => 'ROLE_ADMIN', 'scope' => 'global'],
			['idpGroup' => 'super', 'targetRole' => 'ROLE_SUPER_ADMIN', 'scope' => 'site'],
		]);

		$user = new User();
		$rolesProp = new ObjectProperty();
		$rolesProp->setName('roles');
		$rolesProp->setObject($user);
		// User has manual ROLE_MANAGER plus previously SSO-managed ROLE_AUTHOR.
		$rolesProp->setValue([5 => ['ROLE_MANAGER', 'ROLE_AUTHOR']]);
		$user->getProperties()->set('roles', $rolesProp);

		$identity = new SsoUserIdentity(1, 10, 'sub-123');
		$identity->setManagedRolesForScope(5, ['ROLE_AUTHOR']);

		// User moved from "authors" to "editors" + attempted "global-admins" & "super".
		$assertion = new SsoAssertion('sub-123', 'u@corp.test', true, 'u', ['editors', 'global-admins', 'super'], true);

		$sync->synchronize($provider, $identity, $user, $assertion, 5);

		$updatedRoles = $user->getProperties()->get('roles')?->getValue();
		self::assertIsArray($updatedRoles);
		// ROLE_AUTHOR removed, ROLE_EDITOR added, manual ROLE_MANAGER preserved,
		// ROLE_SUPER_ADMIN and global ROLE_ADMIN blocked for site-scoped provider.
		self::assertSame(['ROLE_EDITOR', 'ROLE_MANAGER'], $updatedRoles[5]);
		self::assertArrayNotHasKey(0, $updatedRoles);
		self::assertSame(['ROLE_EDITOR'], $identity->getManagedRolesForScope(5));
	}

	public function testGlobalProviderDoesNotPromoteSiteMappingsToGlobalWhenNoSiteResolved(): void
	{
		$em = self::createStub(EntityManagerInterface::class);
		$sync = new SsoRoleSynchronizer($em);

		$provider = new SsoProvider(siteId: 0, slug: 'global-idp', name: 'Global IdP', protocol: SsoProvider::PROTOCOL_OIDC);
		$provider->setRoleMappings([
			['idpGroup' => 'editors', 'targetRole' => 'ROLE_EDITOR', 'scope' => 'site'],
			['idpGroup' => 'global-admins', 'targetRole' => 'ROLE_ADMIN', 'scope' => 'global'],
		]);

		$assertion = new SsoAssertion('sub-999', 'u@corp.test', true, 'u', ['editors', 'global-admins'], true);
		$desired = $sync->computeDesiredRoles($provider, $assertion, 0);

		self::assertSame([0 => ['ROLE_ADMIN']], $desired);
	}
}
