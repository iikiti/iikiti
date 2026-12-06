<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Performance;

use iikiti\CMS\Cache\CachingStrategyRegistry;
use iikiti\CMS\Cache\Strategy\DoctrineResultCacheStrategy;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Service\CacheState;
use iikiti\CMS\Service\DatabaseCacheManager;
use iikiti\Extension\MfaWebauthn\Security\WebauthnPasskeyAuthenticator;
use iikiti\Extension\SsoOidc\Security\SsoAuthenticator;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

final class PerformanceOptimizationsTest extends TestCase
{
	public function testDatabaseCacheManagerMemoizesPersistsDefaultAndBumpsRaceSafely(): void
	{
		$pool = new ArrayAdapter();
		$state = new CacheState();
		$registry = new CachingStrategyRegistry([new DoctrineResultCacheStrategy($pool, $state)]);
		$managerA = new DatabaseCacheManager($pool, $state, $registry, 300, null, 3600);
		$managerB = new DatabaseCacheManager($pool, $state, $registry, 300, null, 3600);

		self::assertSame(3600, $managerA->getBootstrapTtl());
		self::assertSame(1, $managerA->getGeneration(Site::class));
		// Default generation 1 was persisted into the shared pool.
		self::assertTrue($pool->getItem('db_cache_generation_iikiti_CMS_Entity_Object_Site')->isHit());

		// Worker B bumps generation 1 -> 2 while Worker A still has 1 memoized.
		$managerB->bumpGeneration(Site::class);
		self::assertSame(2, $managerB->getGeneration(Site::class));

		// Worker A bumping must advance past stored 2 to 3 (not overwrite with 1+1=2).
		$managerA->bumpGeneration(Site::class);
		self::assertSame(3, $managerA->getGeneration(Site::class));

		$managerA->reset();
		self::assertSame(3, $managerA->getGeneration(Site::class));
	}

	public function testWebauthnAuthenticatorShortCircuitsBeforeActivationCheckOnNonMatchingPath(): void
	{
		$appRepo = $this->createMock(\iikiti\CMS\Repository\Object\ApplicationRepository::class);
		$appRepo->expects(self::never())->method('findFirstWithProperties');
		$activationChecker = new PluginActivationChecker(
			new \iikiti\CMS\Plugin\PluginRegistry([]),
			self::createStub(\iikiti\CMS\Registry\SiteRegistry::class),
			null,
			$appRepo,
		);

		$lazyCalled = false;
		$authenticator = new WebauthnPasskeyAuthenticator(
			static function () use (&$lazyCalled): never {
				$lazyCalled = true;
				throw new \LogicException('WebauthnService should not be instantiated on GET /.');
			},
			self::createStub(CsrfTokenManagerInterface::class),
			new \iikiti\CMS\Security\TargetPathStorage(self::createStub(\Symfony\Component\HttpFoundation\RequestStack::class)),
			self::createStub(UrlGeneratorInterface::class),
			$activationChecker,
		);

		self::assertFalse($authenticator->supports(Request::create('/', 'GET')));
		self::assertFalse($authenticator->supports(Request::create('/admin', 'GET')));
		self::assertFalse($lazyCalled);
	}

	public function testSsoAuthenticatorShortCircuitsBeforeActivationCheckOnNonMatchingPath(): void
	{
		$appRepo = $this->createMock(\iikiti\CMS\Repository\Object\ApplicationRepository::class);
		$appRepo->expects(self::never())->method('findFirstWithProperties');
		$activationChecker = new PluginActivationChecker(
			new \iikiti\CMS\Plugin\PluginRegistry([]),
			self::createStub(\iikiti\CMS\Registry\SiteRegistry::class),
			null,
			$appRepo,
		);

		$lazyCalled = false;
		$never = static function () use (&$lazyCalled): never {
			$lazyCalled = true;
			throw new \LogicException('SSO service should not be instantiated on GET /.');
		};

		$authenticator = new SsoAuthenticator(
			$never,
			$never,
			$never,
			$never,
			$never,
			self::createStub(UrlGeneratorInterface::class),
			new \iikiti\CMS\Security\TargetPathStorage(self::createStub(\Symfony\Component\HttpFoundation\RequestStack::class)),
			$activationChecker,
			$never,
			$never,
		);

		self::assertFalse($authenticator->supports(Request::create('/', 'GET')));
		self::assertFalse($authenticator->supports(Request::create('/login', 'GET')));
		self::assertFalse($lazyCalled);
	}
}
