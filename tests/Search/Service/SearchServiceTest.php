<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Search\Service;

use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\CMS\Search\Entity\SearchIndex;
use iikiti\CMS\Search\Enum\SearchIndexType;
use iikiti\CMS\Search\Event\SearchEvent;
use iikiti\CMS\Search\Event\SearchEvents;
use iikiti\CMS\Search\Repository\SearchFilterRepository;
use iikiti\CMS\Search\Repository\SearchIndexRepository;
use iikiti\CMS\Search\Service\SearchParams;
use iikiti\CMS\Search\Service\SearchResult;
use iikiti\CMS\Search\Service\SearchService;
use iikiti\CMS\Search\Strategy\SearchEngineInterface;
use iikiti\CMS\Search\Strategy\SearchEngineRegistry;
use iikiti\CMS\Search\Strategy\SearchFilterRegistry;
use iikiti\CMS\Security\SiteAccessPolicy;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Security\Core\Role\RoleHierarchy;

final class SearchServiceTest extends TestCase
{
	public function testSearchBySlugFrontendEnforcesPublicAllowedTypes(): void
	{
		$index = new SearchIndex('frontend', 'Frontend', SearchIndexType::Frontend);
		$indexRepo = $this->createStub(SearchIndexRepository::class);
		$indexRepo->method('findBySlug')->willReturn($index);

		$filterRepo = $this->createStub(SearchFilterRepository::class);
		$filterRepo->method('findEnabledByIndex')->willReturn([]);

		$engine = $this->createMock(SearchEngineInterface::class);
		$engine->method('getName')->willReturn('postgresql');
		$engine->expects(self::once())->method('search')->with(
			$index,
			self::callback(static fn (SearchParams $params): bool => $params->allowedTypes === SearchService::DEFAULT_PUBLIC_ALLOWED_TYPES
				&& false === $params->includeAllSites
				&& false === $params->includePrivateAssets),
			'refund policy',
		)->willReturn(new SearchResult());

		$service = new SearchService(
			new SearchEngineRegistry([$engine], 'postgresql'),
			$indexRepo,
			$filterRepo,
			new SearchFilterRegistry([]),
			new EventDispatcher(),
			$this->createStub(Security::class),
			true,
		);

		$service->searchBySlug('frontend', 'refund policy');
	}

	public function testHandledEmptyEventResultShortCircuitsEngineExecution(): void
	{
		$index = new SearchIndex('admin', 'Admin', SearchIndexType::Admin);
		$indexRepo = $this->createStub(SearchIndexRepository::class);
		$indexRepo->method('findBySlug')->willReturn($index);

		$filterRepo = $this->createStub(SearchFilterRepository::class);
		$filterRepo->method('findEnabledByIndex')->willReturn([]);

		$engine = $this->createMock(SearchEngineInterface::class);
		$engine->method('getName')->willReturn('postgresql');
		$engine->expects(self::never())->method('search');

		$dispatcher = new EventDispatcher();
		$dispatcher->addListener(SearchEvents::SEARCH, static function (SearchEvent $event): void {
			$event->setResult(new SearchResult(hits: [], total: 0, mode: SearchParams::MODE_HYBRID));
		});

		$security = $this->createStub(Security::class);
		$security->method('isGranted')->willReturn(true);

		$service = new SearchService(
			new SearchEngineRegistry([$engine], 'postgresql'),
			$indexRepo,
			$filterRepo,
			new SearchFilterRegistry([]),
			$dispatcher,
			$security,
			true,
		);

		$result = $service->searchAdmin('empty hybrid');
		self::assertSame(SearchParams::MODE_HYBRID, $result->mode);
		self::assertSame([], $result->hits);
	}

	public function testSearchAdminClampsIncludeAllSitesForSiteScopedAdmin(): void
	{
		$index = new SearchIndex('admin', 'Admin', SearchIndexType::Admin);
		$indexRepo = $this->createStub(SearchIndexRepository::class);
		$indexRepo->method('findBySlug')->willReturn($index);

		$filterRepo = $this->createStub(SearchFilterRepository::class);
		$filterRepo->method('findEnabledByIndex')->willReturn([]);

		$engine = $this->createMock(SearchEngineInterface::class);
		$engine->method('getName')->willReturn('postgresql');
		$engine->expects(self::once())->method('search')->with(
			$index,
			self::callback(static fn (SearchParams $params): bool => false === $params->includeAllSites && true === $params->includePrivateAssets),
			'retreat',
		)->willReturn(new SearchResult());

		$user = $this->createStub(User::class);
		$user->method('getGlobalRoles')->willReturn([]);
		$security = $this->createStub(Security::class);
		$security->method('isGranted')->willReturn(true);
		$security->method('getUser')->willReturn($user);

		$policy = new SiteAccessPolicy(
			$this->createStub(SiteRepository::class),
			new RoleHierarchy([]),
		);

		$service = new SearchService(
			new SearchEngineRegistry([$engine], 'postgresql'),
			$indexRepo,
			$filterRepo,
			new SearchFilterRegistry([]),
			new EventDispatcher(),
			$security,
			true,
			$policy,
		);

		$service->searchAdmin('retreat', [], true);
	}
}
