<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Registry;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\Object\Application;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Registry\ApplicationRegistry;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Object\SiteRepository;
use PHPUnit\Framework\TestCase;

final class ApplicationRegistryTest extends TestCase
{
	protected function tearDown(): void
	{
		while (SiteRegistry::hasCurrent()) {
			SiteRegistry::popSite();
		}
		parent::tearDown();
	}

	public function testMemoizesPerSiteInstanceAndCachesNullMisses(): void
	{
		$siteA = new Site();
		$siteB = new Site();
		$appA = new Application();

		$siteRepo = $this->createMock(SiteRepository::class);
		$siteRepo->expects(self::exactly(2))->
			method('getApplicationBySite')->
			willReturnCallback(static fn (Site $site): ?Application => $site === $siteA ? $appA : null);

		$em = self::createStub(EntityManagerInterface::class);
		$em->method('getRepository')->willReturn($siteRepo);

		$siteRegistry = new \ReflectionClass(SiteRegistry::class)->newInstanceWithoutConstructor();
		SiteRegistry::pushSite($siteA);

		$registry = new ApplicationRegistry($em, $siteRegistry);

		self::assertSame($appA, $registry->getCurrent());
		self::assertSame($appA, $registry->findCurrent());
		self::assertTrue($registry->hasCurrentApplication());

		// Switch site via pushSite/popSite: must resolve $siteB without leaking $appA
		SiteRegistry::pushSite($siteB);
		self::assertNull($registry->findCurrent());
		self::assertFalse($registry->hasCurrentApplication());
		SiteRegistry::popSite();

		// Back to $siteA: still memoized, no extra repository call
		self::assertSame($appA, $registry->getCurrent());
	}

	public function testResetClearsMemoizedApplications(): void
	{
		$site = new Site();
		$app1 = new Application();
		$app2 = new Application();

		$siteRepo = $this->createMock(SiteRepository::class);
		$siteRepo->expects(self::exactly(2))->
			method('getApplicationBySite')->
			with($site)->
			willReturnOnConsecutiveCalls($app1, $app2);

		$em = self::createStub(EntityManagerInterface::class);
		$em->method('getRepository')->willReturn($siteRepo);

		$siteRegistry = new \ReflectionClass(SiteRegistry::class)->newInstanceWithoutConstructor();
		SiteRegistry::pushSite($site);

		$registry = new ApplicationRegistry($em, $siteRegistry);

		self::assertSame($app1, $registry->getCurrent());
		$registry->reset();
		self::assertSame($app2, $registry->getCurrent());
	}
}
