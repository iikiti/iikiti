<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Search\Api;

use iikiti\CMS\Controller\Api\SearchQueryController;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Enum\UserRoleEnum;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\CMS\Search\Entity\SearchFilter;
use iikiti\CMS\Search\Entity\SearchIndex;
use iikiti\CMS\Search\Enum\SearchFilterVisibility;
use iikiti\CMS\Search\Enum\SearchIndexType;
use iikiti\CMS\Search\Repository\SearchFilterRepository;
use iikiti\CMS\Search\Repository\SearchIndexRepository;
use iikiti\CMS\Search\Service\SearchHit;
use iikiti\CMS\Search\Service\SearchParams;
use iikiti\CMS\Search\Service\SearchResult;
use iikiti\CMS\Search\Service\SearchService;
use iikiti\CMS\Search\Strategy\SearchEngineInterface;
use iikiti\CMS\Search\Strategy\SearchEngineRegistry;
use iikiti\CMS\Search\Strategy\SearchFilterRegistry;
use iikiti\CMS\Security\SiteAccessPolicy;
use Psr\Container\ContainerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Role\RoleHierarchy;
use PHPUnit\Framework\TestCase;

final class SearchQueryControllerTest extends TestCase
{
	public function testPublicSearchAllowlistsFiltersAndStripsInternalDiagnostics(): void
	{
		$index = new SearchIndex('frontend', 'Frontend', SearchIndexType::Frontend);
		$indexId = new \ReflectionProperty(SearchIndex::class, 'id');
		$indexId->setValue($index, 1);

		$publicFilter = new SearchFilter('category', 'Category');
		$publicFilter->setVisibility(SearchFilterVisibility::PublicFrontend);

		$indexRepo = $this->createStub(SearchIndexRepository::class);
		$indexRepo->method('findBySlug')->willReturn($index);

		$filterRepo = $this->createStub(SearchFilterRepository::class);
		$filterRepo->method('findEnabledByIndex')->willReturn([$publicFilter]);

		$engine = $this->createMock(SearchEngineInterface::class);
		$engine->method('getName')->willReturn('postgresql');
		$engine->expects(self::once())->method('search')->with(
			$index,
			self::callback(static fn (SearchParams $p): bool => ['category' => 'policy'] === $p->filters
				&& SearchParams::MODE_HYBRID === $p->mode
				&& false === $p->includeScoreDetails),
			'refund policy',
		)->willReturn(new SearchResult(
			hits: [new SearchHit(12, 'Page', 0.88, ['title' => 'Refunds', '_scores' => ['rrf' => 0.03]], ['snippet' => '<b>Refund</b>'])],
			total: 1,
			limit: 10,
			offset: 0,
			elapsedMs: 4.2,
			mode: SearchParams::MODE_LEXICAL,
			degraded: true,
			degradedReason: 'pgvector extension is not installed',
		));

		$service = new SearchService(
			new SearchEngineRegistry([$engine], 'postgresql'),
			$indexRepo,
			$filterRepo,
			new SearchFilterRegistry([]),
			new EventDispatcher(),
			$this->createStub(Security::class),
			true,
		);

		$controller = new SearchQueryController(
			$service,
			new SiteAccessPolicy($this->createStub(SiteRepository::class), new RoleHierarchy([])),
		);

		$request = Request::create('/api/search', 'GET', [
			'q' => 'refund policy',
			'limit' => '10',
			'filters' => ['category' => 'policy', 'secret_field' => 'hack'],
		]);
		$response = $controller->searchPublic($request);

		self::assertSame(200, $response->getStatusCode());
		$payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
		self::assertArrayNotHasKey('degradedReason', $payload);
		self::assertArrayNotHasKey('_scores', $payload['hits'][0]['data']);
		self::assertArrayNotHasKey('scores', $payload['hits'][0]);
		self::assertSame('Refunds', $payload['hits'][0]['data']['title']);
	}

	public function testPublicSearchRejectsEmptyQueryAndInvalidMode(): void
	{
		$service = new SearchService(
			new SearchEngineRegistry([], 'postgresql'),
			$this->createStub(SearchIndexRepository::class),
			$this->createStub(SearchFilterRepository::class),
			new SearchFilterRegistry([]),
			new EventDispatcher(),
			$this->createStub(Security::class),
			true,
		);
		$controller = new SearchQueryController(
			$service,
			new SiteAccessPolicy($this->createStub(SiteRepository::class), new RoleHierarchy([])),
		);

		self::assertSame(400, $controller->searchPublic(Request::create('/api/search', 'GET', ['q' => '   ']))->getStatusCode());
		self::assertSame(400, $controller->searchPublic(Request::create('/api/search', 'GET', ['q' => 'ok', 'mode' => 'magic']))->getStatusCode());
	}

	public function testAdminSearchIncludesDebugScoresAndRespectsGlobalAdmin(): void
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
			self::callback(static fn (SearchParams $p): bool => true === $p->includeAllSites && true === $p->includeScoreDetails),
			'team retreat',
		)->willReturn(new SearchResult(
			hits: [new SearchHit(9, 'UploadedDigitalAsset', 0.032, ['title' => 'Retreat.jpg', '_scores' => ['rrf' => 0.032, 'semanticScore' => 0.89]])],
			total: 1,
			mode: SearchParams::MODE_HYBRID,
			degraded: false,
		));

		$user = $this->createStub(User::class);
		$user->method('getGlobalRoles')->willReturn([UserRoleEnum::from('ROLE_SUPER_ADMIN')]);

		$security = $this->createStub(Security::class);
		$security->method('isGranted')->willReturn(true);
		$security->method('getUser')->willReturn($user);

		$policy = new SiteAccessPolicy($this->createStub(SiteRepository::class), new RoleHierarchy(['ROLE_SUPER_ADMIN' => ['ROLE_ADMIN']]));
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

		$authChecker = $this->createStub(AuthorizationCheckerInterface::class);
		$authChecker->method('isGranted')->willReturn(true);
		$tokenStorage = $this->createStub(\Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface::class);
		$token = $this->createStub(\Symfony\Component\Security\Core\Authentication\Token\TokenInterface::class);
		$token->method('getUser')->willReturn($user);
		$tokenStorage->method('getToken')->willReturn($token);

		$container = $this->createStub(ContainerInterface::class);
		$container->method('has')->willReturnCallback(static fn (string $id): bool => in_array($id, ['security.authorization_checker', 'security.token_storage'], true));
		$container->method('get')->willReturnCallback(static fn (string $id): mixed => match ($id) {
			'security.authorization_checker' => $authChecker,
			'security.token_storage' => $tokenStorage,
			default => null,
		});

		$controller = new SearchQueryController($service, $policy);
		$controller->setContainer($container);

		$response = $controller->searchAdmin(Request::create('/api/admin/search/query', 'GET', [
			'q' => 'team retreat',
			'debug' => '1',
		]));

		self::assertSame(200, $response->getStatusCode());
		$payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
		self::assertSame(SearchParams::MODE_HYBRID, $payload['mode']);
		self::assertSame(0.032, $payload['hits'][0]['scores']['rrf']);
		self::assertArrayNotHasKey('_scores', $payload['hits'][0]['data']);
	}
}
