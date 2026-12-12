<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin\SsoScim;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Entity\ObjectProperty;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\CMS\Repository\Object\UserGroupRepository;
use iikiti\CMS\Security\ManagedRoleReconciler;
use iikiti\CMS\Security\UserGroupMembershipService;
use iikiti\Extension\SsoOidc\Entity\SsoProvider;
use iikiti\Extension\SsoOidc\Repository\SsoProviderRepository;
use iikiti\Extension\SsoScim\Entity\ScimClient;
use iikiti\Extension\SsoScim\Repository\ScimClientRepository;
use iikiti\Extension\SsoScim\Repository\ScimResourceRepository;
use iikiti\Extension\SsoScim\Security\ScimTokenGenerator;
use iikiti\Extension\SsoScim\Service\ScimClientAdminApi;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Security\Core\Role\RoleHierarchy;

final class ScimClientAdminApiTest extends TestCase
{
	public function testSiteManagerCannotConfigureRoleAboveOwnPrivileges(): void
	{
		$hierarchy = new RoleHierarchy([
			'ROLE_ADMIN' => ['ROLE_SITE_MANAGER'],
			'ROLE_SITE_MANAGER' => ['ROLE_EDITOR'],
			'ROLE_EDITOR' => ['ROLE_USER'],
		]);

		$api = new ScimClientAdminApi(
			entityManager: self::createStub(EntityManagerInterface::class),
			clients: self::createStub(ScimClientRepository::class),
			resources: self::createStub(ScimResourceRepository::class),
			tokenGenerator: new ScimTokenGenerator(),
			roleReconciler: new ManagedRoleReconciler(),
			roleHierarchy: $hierarchy,
			sites: self::createStub(SiteRepository::class),
			userGroups: self::createStub(UserGroupRepository::class),
			memberships: self::createStub(UserGroupMembershipService::class),
		);

		$siteManager = $this->makeActor([5 => ['ROLE_SITE_MANAGER']]);

		$this->expectException(AccessDeniedHttpException::class);
		$api->createClient($siteManager, [
			'siteId' => 5,
			'name' => 'Site 5 SCIM',
			'roleMappings' => [
				['scimValue' => 'admins', 'targetRole' => 'ROLE_ADMIN', 'scope' => 'site'],
			],
		]);
	}

	public function testSiteManagerCannotBindGlobalOrCrossSiteSsoProvider(): void
	{
		$hierarchy = new RoleHierarchy(['ROLE_SITE_MANAGER' => ['ROLE_USER']]);

		$globalProvider = self::createStub(SsoProvider::class);
		$globalProvider->method('getSiteId')->willReturn(0);
		$ssoRepo = self::createStub(SsoProviderRepository::class);
		$ssoRepo->method('find')->willReturn($globalProvider);

		$api = new ScimClientAdminApi(
			entityManager: self::createStub(EntityManagerInterface::class),
			clients: self::createStub(ScimClientRepository::class),
			resources: self::createStub(ScimResourceRepository::class),
			tokenGenerator: new ScimTokenGenerator(),
			roleReconciler: new ManagedRoleReconciler(),
			roleHierarchy: $hierarchy,
			sites: self::createStub(SiteRepository::class),
			userGroups: self::createStub(UserGroupRepository::class),
			memberships: self::createStub(UserGroupMembershipService::class),
			ssoProviders: $ssoRepo,
		);

		$siteManager = $this->makeActor([5 => ['ROLE_SITE_MANAGER']]);

		$this->expectException(AccessDeniedHttpException::class);
		$api->createClient($siteManager, [
			'siteId' => 5,
			'name' => 'Site 5 SCIM',
			'ssoProviderId' => 1,
		]);
	}

	public function testListClientsFiltersToActorManageableScopes(): void
	{
		$hierarchy = new RoleHierarchy(['ROLE_SITE_MANAGER' => ['ROLE_USER']]);
		$globalClient = new ScimClient(0, 'Global', str_repeat('a', 64), 'scim1_g');
		$site5Client = new ScimClient(5, 'Site 5', str_repeat('b', 64), 'scim1_5');
		$site9Client = new ScimClient(9, 'Site 9', str_repeat('c', 64), 'scim1_9');

		$clientRepo = self::createStub(ScimClientRepository::class);
		$clientRepo->method('findAll')->willReturn([$globalClient, $site5Client, $site9Client]);

		$api = new ScimClientAdminApi(
			entityManager: self::createStub(EntityManagerInterface::class),
			clients: $clientRepo,
			resources: self::createStub(ScimResourceRepository::class),
			tokenGenerator: new ScimTokenGenerator(),
			roleReconciler: new ManagedRoleReconciler(),
			roleHierarchy: $hierarchy,
			sites: self::createStub(SiteRepository::class),
			userGroups: self::createStub(UserGroupRepository::class),
			memberships: self::createStub(UserGroupMembershipService::class),
		);

		$siteManager = $this->makeActor([5 => ['ROLE_SITE_MANAGER']]);
		$visible = $api->listClients($siteManager);

		self::assertCount(1, $visible);
		self::assertSame(5, $visible[0]->getSiteId());
	}

	/**
	 * @param array<int, list<string>> $roles
	 */
	private function makeActor(array $roles): User
	{
		$user = new User();
		$rProp = new ObjectProperty();
		$rProp->setName('roles');
		$rProp->setValue($roles);
		$rProp->setObject($user);
		$user->getProperties()->set('roles', $rProp);

		return $user;
	}
}
