<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Security;

use iikiti\CMS\Entity\Object\UserGroup;
use iikiti\CMS\Repository\Object\UserGroupRepository;
use iikiti\CMS\Security\UserGroupMembershipService;
use iikiti\Extension\SsoOidc\Entity\SsoProvider;
use iikiti\Extension\SsoOidc\Service\SsoGroupSynchronizer;
use PHPUnit\Framework\TestCase;

final class SsoGroupSynchronizerTest extends TestCase
{
	public function testSiteScopedProviderRejectsCrossSiteGlobalSystemAndAclGroups(): void
	{
		$repo = $this->createStub(UserGroupRepository::class);
		$memberships = $this->createStub(UserGroupMembershipService::class);
		$sync = new SsoGroupSynchronizer($repo, $memberships);

		$siteProvider = new SsoProvider(10, 'okta', 'Okta', SsoProvider::PROTOCOL_OIDC);

		$sameSitePlain = new UserGroup();
		$sameSitePlain->setSiteId(10);
		self::assertTrue($sync->isGroupAllowedForProvider($siteProvider, $sameSitePlain));

		$otherSite = new UserGroup();
		$otherSite->setSiteId(20);
		self::assertFalse($sync->isGroupAllowedForProvider($siteProvider, $otherSite));

		$globalGroup = new UserGroup();
		$globalGroup->setSiteId(0);
		self::assertFalse($sync->isGroupAllowedForProvider($siteProvider, $globalGroup));

		$systemGroup = new UserGroup();
		$systemGroup->setSiteId(10);
		$systemGroup->setSystem(true);
		self::assertFalse($sync->isGroupAllowedForProvider($siteProvider, $systemGroup));

		$aclGroup = new UserGroup();
		$aclGroup->setSiteId(10);
		$aclGroup->setPermissions(['page' => ['*' => ['write']]]);
		self::assertFalse($sync->isGroupAllowedForProvider($siteProvider, $aclGroup));

		$globalPrivilegedProvider = new SsoProvider(0, 'corp', 'Corp', SsoProvider::PROTOCOL_OIDC);
		$globalPrivilegedProvider->setAllowPrivilegedRoleMapping(true);
		self::assertTrue($sync->isGroupAllowedForProvider($globalPrivilegedProvider, $aclGroup));
	}
}
