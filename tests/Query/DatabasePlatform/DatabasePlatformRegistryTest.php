<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Query\DatabasePlatform;

use iikiti\CMS\Query\DatabasePlatform\DatabasePlatformRegistry;
use iikiti\CMS\Query\DatabasePlatform\PostgreSQL\PostgreSQLPlatformStrategy;
use iikiti\CMS\Tests\Query\CreatesQueryBuilders;
use PHPUnit\Framework\TestCase;

final class DatabasePlatformRegistryTest extends TestCase
{
	use CreatesQueryBuilders;

	public function testConstructorRegistersStrategies(): void
	{
		$registry = $this->createRegistry();

		self::assertTrue($registry->has('postgresql'));
		self::assertSame('postgresql', $registry->getDefaultStrategy());
	}

	public function testRegisterAndUnregister(): void
	{
		$registry = $this->createRegistry();
		$strategy = new PostgreSQLPlatformStrategy();

		$registry->register('custom', $strategy);
		self::assertSame($strategy, $registry->get('custom'));

		$registry->unregister('custom');
		self::assertFalse($registry->has('custom'));
		self::assertNull($registry->get('custom'));
	}

	public function testResolveByNameAndFallback(): void
	{
		$registry = $this->createRegistry();

		self::assertSame('postgresql', $registry->resolve()->getName());
		self::assertSame('postgresql', $registry->resolve('unknown')->getName());
	}

	public function testResolveForConnectionDetectsPlatform(): void
	{
		$registry = $this->createRegistry();

		self::assertSame('postgresql', $registry->resolveForConnection($this->createConnection())->getName());
	}

	public function testAllAndDescribe(): void
	{
		$registry = $this->createRegistry();

		self::assertCount(1, $registry->all());
		self::assertSame([['name' => 'postgresql', 'label' => 'PostgreSQL']], $registry->describe());
	}

	private function createRegistry(): DatabasePlatformRegistry
	{
		return new DatabasePlatformRegistry(
			[new PostgreSQLPlatformStrategy()],
			PostgreSQLPlatformStrategy::NAME
		);
	}
}
