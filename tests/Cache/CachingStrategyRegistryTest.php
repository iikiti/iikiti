<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Cache;

use iikiti\CMS\Cache\CachingStrategyRegistry;
use iikiti\CMS\Cache\Strategy\NoCacheStrategy;
use PHPUnit\Framework\TestCase;

final class CachingStrategyRegistryTest extends TestCase
{
	public function testRegistersStrategiesFromConstructorIterable(): void
	{
		$noCache = new NoCacheStrategy();
		$registry = new CachingStrategyRegistry([$noCache], 'none');

		self::assertTrue($registry->hasStrategy('none'));
		self::assertSame($noCache, $registry->getStrategy('none'));
		self::assertSame('none', $registry->getDefaultStrategy());
	}

	public function testRuntimeRegistration(): void
	{
		$registry = new CachingStrategyRegistry();
		self::assertFalse($registry->hasStrategy('none'));

		$noCache = new NoCacheStrategy();
		$registry->register('none', $noCache);

		self::assertTrue($registry->hasStrategy('none'));
		self::assertSame($noCache, $registry->getStrategy('none'));
	}

	public function testRuntimeRegistrationReplacesExisting(): void
	{
		$registry = new CachingStrategyRegistry();

		$first = new NoCacheStrategy();
		$second = new NoCacheStrategy();
		$registry->register('none', $first);
		$registry->register('none', $second);

		self::assertSame($second, $registry->getStrategy('none'));
	}

	public function testUnregister(): void
	{
		$registry = new CachingStrategyRegistry();
		$registry->register('none', new NoCacheStrategy());

		$registry->unregister('none');

		self::assertFalse($registry->hasStrategy('none'));
		self::assertNull($registry->getStrategy('none'));
	}

	public function testGetStrategyReturnsNullForUnknown(): void
	{
		$registry = new CachingStrategyRegistry();
		self::assertNull($registry->getStrategy('unknown'));
	}

	public function testSetDefaultStrategy(): void
	{
		$registry = new CachingStrategyRegistry([], 'doctrine_result_cache');
		self::assertSame('doctrine_result_cache', $registry->getDefaultStrategy());

		$registry->setDefaultStrategy('none');
		self::assertSame('none', $registry->getDefaultStrategy());
	}

	public function testGetAvailableStrategiesReturnsMetadata(): void
	{
		$registry = new CachingStrategyRegistry([new NoCacheStrategy()], 'none');

		$available = $registry->getAvailableStrategies();
		self::assertCount(1, $available);

		$metadata = $available[0];
		self::assertSame('none', $metadata->name);
		self::assertSame('Disabled', $metadata->label);
		self::assertSame([], $metadata->capabilities);
	}
}
