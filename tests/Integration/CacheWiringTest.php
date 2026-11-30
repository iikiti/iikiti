<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Integration;

use iikiti\CMS\Cache\CachingStrategyRegistry;
use iikiti\CMS\Cache\Strategy\DoctrineResultCacheStrategy;
use iikiti\CMS\Event\Subscriber\BatchCacheDisablerSubscriber;
use iikiti\CMS\Service\CacheState;
use iikiti\CMS\Service\DatabaseCacheManager;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Verifies the database cache services are wired into the kernel.
 */
final class CacheWiringTest extends KernelTestCase
{
	public function testCacheServicesAreRegistered(): void
	{
		self::bootKernel();
		$container = self::getContainer();

		self::assertInstanceOf(CacheState::class, $container->get(CacheState::class));
		self::assertInstanceOf(DatabaseCacheManager::class, $container->get(DatabaseCacheManager::class));
		self::assertInstanceOf(
			CachingStrategyRegistry::class,
			$container->get(CachingStrategyRegistry::class)
		);
		self::assertInstanceOf(
			BatchCacheDisablerSubscriber::class,
			$container->get(BatchCacheDisablerSubscriber::class)
		);
	}

	public function testDefaultStrategiesAreRegistered(): void
	{
		self::bootKernel();
		$container = self::getContainer();

		/** @var CachingStrategyRegistry $registry */
		$registry = $container->get(CachingStrategyRegistry::class);

		self::assertTrue($registry->hasStrategy(DoctrineResultCacheStrategy::NAME));
		self::assertTrue($registry->hasStrategy('none'));

		$names = array_map(
			static fn (object $metadata): string => $metadata->name,
			$registry->getAvailableStrategies()
		);
		self::assertContains(DoctrineResultCacheStrategy::NAME, $names);
		self::assertContains('none', $names);
	}

	public function testStrategiesExposeMetadataForEnumeration(): void
	{
		self::bootKernel();
		$container = self::getContainer();

		/** @var CachingStrategyRegistry $registry */
		$registry = $container->get(CachingStrategyRegistry::class);
		$metadata = $registry->getStrategy(DoctrineResultCacheStrategy::NAME);

		self::assertNotNull($metadata);
		self::assertSame('Doctrine ORM Result Cache', $metadata->getLabel());
		self::assertNotSame('', $metadata->getDescription());
		self::assertContains('query_level', $metadata->getCapabilities());
	}
}
