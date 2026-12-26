<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Search\Service;

use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Entity\ObjectProperty;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\CMS\Search\Service\SearchViewerContextResolver;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\CMS\Security\UserGroupMembershipService;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\Role\RoleHierarchy;

final class SearchViewerContextResolverTest extends TestCase
{
	public function testAnonymousViewerOnPublicSite(): void
	{
		$security = $this->createStub(Security::class);
		$security->method('getUser')->willReturn(null);

		$resolver = new SearchViewerContextResolver($security);
		$site = new Site();
		$context = $resolver->resolve($site);

		self::assertNull($context->viewer);
		self::assertFalse($context->authenticated);
		self::assertFalse($context->isSiteAdmin);
		self::assertSame([], $context->groupIds);
		self::assertSame('public', $context->siteDefaultAccessMode);
		self::assertSame([], $context->siteDefaultGroupIds);
	}

	public function testAuthenticatedSiteAdminWithGroups(): void
	{
		$user = new User();
		$ref = new \ReflectionProperty($user, 'id');
		$ref->setValue($user, 42);
		$rolesProperty = new ObjectProperty();
		$rolesProperty->setName('roles');
		$rolesProperty->setValue([['ROLE_SUPER_ADMIN']]);
		$user->getProperties()->set('roles', $rolesProperty);

		$site = new Site();

		$security = $this->createStub(Security::class);
		$security->method('getUser')->willReturn($user);

		$siteAccessPolicy = new SiteAccessPolicy(
			$this->createStub(SiteRepository::class),
			new RoleHierarchy([]),
		);

		$membershipService = $this->createStub(UserGroupMembershipService::class);
		$membershipService->method('getEffectiveGroupIdsForUser')->willReturn([10, 20]);

		$resolver = new SearchViewerContextResolver($security, $siteAccessPolicy, null, $membershipService);
		$context = $resolver->resolve($site);

		self::assertSame($user, $context->viewer);
		self::assertTrue($context->authenticated);
		self::assertTrue($context->isSiteAdmin);
		self::assertSame([10, 20], $context->groupIds);
	}

	public function testIncludePrivateAssetsForcesIsSiteAdmin(): void
	{
		$security = $this->createStub(Security::class);
		$security->method('getUser')->willReturn(null);

		$resolver = new SearchViewerContextResolver($security);
		$context = $resolver->resolve(null, includePrivateAssets: true);

		self::assertFalse($context->authenticated);
		self::assertTrue($context->isSiteAdmin);
	}
}
