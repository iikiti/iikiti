<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Security\Debug;

use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Entity\Object\UserGroup;
use iikiti\CMS\Entity\Role;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\CMS\Repository\Object\UserGroupRepository;
use iikiti\CMS\Repository\RoleRepository;
use iikiti\CMS\Security\Debug\PermissionMatrixBuilder;
use iikiti\CMS\Security\DynamicRoleHierarchy;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\CMS\Security\UserGroupMembershipService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\Role\RoleHierarchy;

final class PermissionMatrixBuilderTest extends TestCase
{
	public function testBuildIncludesProvenanceAndFlagsGlobalProtectedSiteGroupRules(): void
	{
		$roleAdmin = new Role('Admin', 'ROLE_ADMIN', ['page' => ['read', 'write']]);
		$roleEditor = new Role('Editor', 'ROLE_EDITOR', ['page' => ['read']]);
		$roleEditor->setCustomPermissions(['page' => ['publish']]);
		$roleSystem = new Role('System', 'ROLE_SYSTEM', ['*' => ['*']]);

		$roleRepo = $this->createStub(RoleRepository::class);
		$roleRepo->method('findBy')->willReturn([$roleSystem, $roleAdmin, $roleEditor]);

		$siteGroup = new UserGroup();
		$this->assignId($siteGroup, 10);
		$siteGroup->setSiteId(5);
		$siteGroup->setName('site5-editors');
		$siteGroup->setLabel('Site 5 Editors');
		$siteGroup->setPermissions([
			'page' => ['*' => ['read', 'write']],
			'user' => ['*' => ['write']],
		]);

		$groupRepo = $this->createStub(UserGroupRepository::class);
		$groupRepo->method('findBy')->willReturn([$siteGroup]);

		$site = new Site();
		$this->assignId($site, 5);
		$site->setProperty('name', 'Test Site');
		$siteRepo = $this->createStub(SiteRepository::class);
		$siteRepo->method('find')->willReturn($site);
		$siteRepo->method('findAll')->willReturn([$site]);

		$dynamicHierarchy = new DynamicRoleHierarchy();
		$roleHierarchy = new RoleHierarchy($dynamicHierarchy->getMergedHierarchy());

		$membershipService = $this->createStub(UserGroupMembershipService::class);
		$membershipService->method('getMemberCountsForGroups')->willReturn([10 => 3]);
		$membershipService->method('getMembershipsWithSourcesForUser')->willReturn([
			['groupId' => 10, 'sources' => ['manual', 'sso:2'], 'joinedAt' => '2026-01-01 00:00:00'],
		]);

		$viewer = new User();
		$this->assignId($viewer, 1);
		$viewer->setProperty('username', 'superadmin');
		$viewer->setProperty('roles', [0 => ['ROLE_SUPER_ADMIN']]);

		$siteAccessPolicy = new SiteAccessPolicy($siteRepo, $roleHierarchy);
		$builder = new PermissionMatrixBuilder(
			$roleRepo,
			$groupRepo,
			$roleHierarchy,
			$dynamicHierarchy,
			$membershipService,
			$siteRepo,
			$siteAccessPolicy,
		);

		$result = $builder->build($viewer, 5, $viewer);

		self::assertSame(5, $result['siteId']);
		self::assertSame('Test Site', $result['siteName']);
		self::assertCount(3, $result['roles']);
		self::assertSame('system_override', $result['roles'][0]['cells']['page'][0]['provenance']);

		$editorRow = $result['roles'][2];
		$pageCellActions = array_column($editorRow['cells']['page'], 'provenance', 'action');
		self::assertSame('default', $pageCellActions['read']);
		self::assertSame('custom', $pageCellActions['publish']);

		self::assertCount(1, $result['userGroups']);
		$rules = $result['userGroups'][0]['rules'];
		$rulesByType = [];
		foreach ($rules as $r) {
			$rulesByType[$r['objectType']] = $r;
		}
		self::assertFalse($rulesByType['page']['blockedByGlobalGuard']);
		self::assertTrue($rulesByType['user']['blockedByGlobalGuard']);
		self::assertSame(['manual', 'sso:2'], $result['highlightUser']['groupMemberships'][0]['sources']);
	}

	public function testSiteAdminCannotInspectGlobalOrOtherSiteMatrix(): void
	{
		$roleRepo = $this->createStub(RoleRepository::class);
		$groupRepo = $this->createStub(UserGroupRepository::class);
		$siteRepo = $this->createStub(SiteRepository::class);
		$otherSite = new Site();
		$this->assignId($otherSite, 99);
		$siteRepo->method('find')->willReturn($otherSite);
		$siteRepo->method('findAll')->willReturn([$otherSite]);

		$dynamicHierarchy = new DynamicRoleHierarchy();
		$roleHierarchy = new RoleHierarchy($dynamicHierarchy->getMergedHierarchy());
		$membershipService = $this->createStub(UserGroupMembershipService::class);
		$siteAccessPolicy = new SiteAccessPolicy($siteRepo, $roleHierarchy);

		$siteAdmin = new User();
		$this->assignId($siteAdmin, 2);
		$siteAdmin->setProperty('username', 'site1admin');
		$siteAdmin->setProperty('roles', [1 => ['ROLE_ADMIN']]);

		$builder = new PermissionMatrixBuilder(
			$roleRepo,
			$groupRepo,
			$roleHierarchy,
			$dynamicHierarchy,
			$membershipService,
			$siteRepo,
			$siteAccessPolicy,
		);

		$this->expectException(AccessDeniedException::class);
		$builder->build($siteAdmin, 0);
	}

	private function assignId(DbObject $entity, int $id): void
	{
		new \ReflectionProperty(DbObject::class, 'id')->setValue($entity, $id);
	}
}
