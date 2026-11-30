<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Query;

use iikiti\CMS\Query\DatabasePlatform\DatabasePlatformRegistry;
use iikiti\CMS\Query\DatabasePlatform\PostgreSQL\PostgreSQLPlatformStrategy;
use iikiti\CMS\Query\PostgreSQLQueryBuilder;
use iikiti\CMS\Query\QueryBuilderFactory;
use PHPUnit\Framework\TestCase;

final class QueryBuilderFactoryTest extends TestCase
{
	use CreatesQueryBuilders;

	public function testCreateDetectsPlatform(): void
	{
		$factory = $this->createFactory();
		$qb = $factory->create();

		self::assertInstanceOf(PostgreSQLQueryBuilder::class, $qb);
		self::assertSame('postgresql', $qb->getPlatformStrategy()->getName());
	}

	public function testCreateWithExplicitStrategy(): void
	{
		$factory = $this->createFactory();
		$qb = $factory->createForStrategy(new PostgreSQLPlatformStrategy());

		self::assertInstanceOf(PostgreSQLQueryBuilder::class, $qb);
	}

	public function testSafetyFlagPropagates(): void
	{
		$factory = new QueryBuilderFactory($this->createConnection(), $this->createRegistry(), false);

		self::assertFalse($factory->create()->isSafetyEnabled());
	}

	public function testExposesConnectionAndRegistry(): void
	{
		$registry = $this->createRegistry();
		$factory = new QueryBuilderFactory($this->createConnection(), $registry, true);

		self::assertSame($registry, $factory->getPlatformRegistry());
	}

	private function createFactory(): QueryBuilderFactory
	{
		return new QueryBuilderFactory($this->createConnection(), $this->createRegistry(), true);
	}

	private function createRegistry(): DatabasePlatformRegistry
	{
		return new DatabasePlatformRegistry(
			[new PostgreSQLPlatformStrategy()],
			PostgreSQLPlatformStrategy::NAME
		);
	}
}
