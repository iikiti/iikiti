<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Search\State;

use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Put;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\ApiResource\SearchIndexResource;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Enum\UserRoleEnum;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\CMS\Search\Entity\SearchIndex;
use iikiti\CMS\Search\Enum\SearchFieldSourceType;
use iikiti\CMS\Search\Enum\SearchIndexType;
use iikiti\CMS\Search\Repository\SearchIndexRepository;
use iikiti\CMS\Search\Service\IndexManager;
use iikiti\CMS\Search\State\Processor\SearchIndexProcessor;
use iikiti\CMS\Search\State\Provider\SearchIndexProvider;
use iikiti\CMS\Search\Strategy\SearchEngineRegistry;
use iikiti\CMS\Security\SiteAccessPolicy;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Security\Core\Role\RoleHierarchy;

final class SearchIndexProcessorTest extends TestCase
{
	public function testSiteAdminCannotEditGlobalIndexAndProviderFiltersByManageableSite(): void
	{
		$site1 = $this->createSite(1);
		$site2 = $this->createSite(2);

		$siteAdmin = $this->createStub(User::class);
		$siteAdmin->method('getGlobalRoles')->willReturn([]);
		$siteAdmin->method('getRegistrationRoles')->willReturnCallback(
			static fn (int|string $siteId): array => 1 === (int) $siteId ? [UserRoleEnum::from('ROLE_ADMIN')] : [],
		);

		$siteRepo = $this->createStub(SiteRepository::class);
		$siteRepo->method('findAll')->willReturn([$site1, $site2]);

		$policy = new SiteAccessPolicy($siteRepo, new RoleHierarchy(['ROLE_SUPER_ADMIN' => ['ROLE_ADMIN']]));
		$security = $this->createStub(Security::class);
		$security->method('getUser')->willReturn($siteAdmin);

		$globalFrontend = new SearchIndex('frontend', 'Frontend', SearchIndexType::Frontend);
		$systemAdmin = new SearchIndex('admin', 'Admin', SearchIndexType::Admin);
		$systemAdmin->setSystemLocked(true);
		$site1Index = (new SearchIndex('site1_custom', 'Site 1'))->setSiteId(1);
		$site2Index = (new SearchIndex('site2_custom', 'Site 2'))->setSiteId(2);

		$repo = $this->createStub(SearchIndexRepository::class);
		$repo->method('find')->willReturn($globalFrontend);
		$repo->method('findAll')->willReturn([$globalFrontend, $systemAdmin, $site1Index, $site2Index]);

		$provider = new SearchIndexProvider($repo, $security, $policy);
		/** @var list<SearchIndexResource> $visible */
		$visible = $provider->provide(new GetCollection(name: 'admin_search_indexes_list'));
		$visibleSlugs = array_map(static fn (SearchIndexResource $r): string => $r->slug, $visible);
		self::assertSame(['frontend', 'site1_custom'], $visibleSlugs);

		$em = $this->createStub(EntityManagerInterface::class);
		$indexManager = new IndexManager(new SearchEngineRegistry([], 'postgresql'), $repo, true);
		$processor = new SearchIndexProcessor($repo, $indexManager, $em, $security, $policy);

		$resource = SearchIndexResource::fromEntity($globalFrontend);
		$this->expectException(AccessDeniedHttpException::class);
		$processor->process($resource, new Put(name: 'admin_search_index_update'), ['id' => 1]);
	}

	public function testRejectsVirtualFieldsUnsafeColumnsAndInvalidFieldNames(): void
	{
		$superAdmin = $this->createStub(User::class);
		$superAdmin->method('getGlobalRoles')->willReturn([UserRoleEnum::from('ROLE_SUPER_ADMIN')]);

		$siteRepo = $this->createStub(SiteRepository::class);
		$policy = new SiteAccessPolicy($siteRepo, new RoleHierarchy(['ROLE_SUPER_ADMIN' => ['ROLE_ADMIN']]));
		$security = $this->createStub(Security::class);
		$security->method('getUser')->willReturn($superAdmin);

		$repo = $this->createStub(SearchIndexRepository::class);
		$em = $this->createStub(EntityManagerInterface::class);
		$processor = new SearchIndexProcessor(
			$repo,
			new IndexManager(new SearchEngineRegistry([], 'postgresql'), $repo, true),
			$em,
			$security,
			$policy,
		);

		$badPayloads = [
			[['name' => 'bad', 'label' => 'bad', 'source_type' => SearchFieldSourceType::Virtual->value, 'source' => '(SELECT token FROM objects)', 'weight' => 1]],
			[['name' => 'tok', 'label' => 'tok', 'source_type' => SearchFieldSourceType::Column->value, 'source' => 'token', 'weight' => 1]],
			[['name' => "bad'name", 'label' => 'bad', 'source_type' => SearchFieldSourceType::Property->value, 'source' => 'title', 'weight' => 1]],
		];

		foreach ($badPayloads as $fields) {
			$resource = new SearchIndexResource(
				slug: 'custom_safe',
				name: 'Safe',
				type: SearchIndexType::Custom->value,
				fields: $fields,
			);
			try {
				$processor->process($resource, new Post(name: 'admin_search_index_create'));
				self::fail('Expected invalid search field definition to be rejected.');
			} catch (UnprocessableEntityHttpException) {
				$this->addToAssertionCount(1);
			}
		}

		// Valid property & safe column pass cleanly
		$valid = new SearchIndexResource(
			slug: 'custom_safe',
			name: 'Safe',
			type: SearchIndexType::Custom->value,
			fields: [
				['name' => 'asset_title', 'label' => 'Title', 'source_type' => SearchFieldSourceType::Column->value, 'source' => 'asset_title', 'weight' => 3],
				['name' => 'title', 'label' => 'Page Title', 'source_type' => SearchFieldSourceType::Property->value, 'source' => 'title', 'weight' => 4],
			],
		);
		$saved = $processor->process($valid, new Post(name: 'admin_search_index_create'));
		self::assertInstanceOf(SearchIndexResource::class, $saved);
		self::assertSame('custom_safe', $saved->slug);
	}

	private function createSite(int $id): Site
	{
		$site = new Site();
		(new \ReflectionProperty(\iikiti\CMS\Entity\DbObject::class, 'id'))->setValue($site, $id);

		return $site;
	}
}
