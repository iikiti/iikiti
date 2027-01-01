<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Runtime;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Query;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Runtime\MultiSiteControlPlaneGuard;
use iikiti\CMS\Runtime\RuntimeModeContext;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

final class MultiSiteControlPlaneGuardTest extends TestCase
{
	public function testAllowsSiteCreationInControlPlaneMode(): void
	{
		$connection = $this->createMock(Connection::class);
		$connection->expects($this->never())->method('fetchOne');

		$guard = $this->createGuard('control_plane', $connection);
		$guard->assertCanCreateSite();
	}

	public function testBlocksSiteCreationInSiteRuntimeMode(): void
	{
		$connection = $this->createMock(Connection::class);
		$connection->expects($this->never())->method('fetchOne');

		$guard = $this->createGuard('site_runtime', $connection);

		$this->expectException(AccessDeniedHttpException::class);
		$this->expectExceptionMessage('Site Runtime');
		$guard->assertCanCreateSite();
	}

	public function testAllowsFirstSiteInMonolithicApiMode(): void
	{
		$connection = $this->createConnectionWithCount(0);
		$guard = $this->createGuard('api', $connection);
		$guard->assertCanCreateSite();
	}

	public function testBlocksSecondSiteInMonolithicApiMode(): void
	{
		$connection = $this->createConnectionWithCount(1);
		$guard = $this->createGuard('api', $connection, 'prod', true);

		$this->expectException(AccessDeniedHttpException::class);
		$this->expectExceptionMessage('Distributed Control Plane');
		$guard->assertCanCreateSite();
	}

	public function testAllowsMultipleSitesInNonProdWhenTestFlagEnabled(): void
	{
		$connection = $this->createConnectionWithCount(2);
		$guard = $this->createGuard('api', $connection, 'test', true);
		$guard->assertCanCreateSite();
	}

	public function testTreatsMissingLookupTableAsZeroSites(): void
	{
		$connection = $this->createMock(Connection::class);
		$connection->method('getDatabasePlatform')->willReturn(new PostgreSQLPlatform());
		$connection->method('quoteSingleIdentifier')->willReturnCallback(static fn (string $id): string => '"'.$id.'"');
		$connection->expects($this->once())->method('fetchOne')->willThrowException(
			new TableNotFoundException(
				new \Doctrine\DBAL\Driver\PDO\Exception('Table not found'),
				new Query('SELECT COUNT(*) FROM object_lookup', [], []),
			),
		);

		$guard = $this->createGuard('api', $connection);
		$guard->assertCanCreateSite();
	}

	private function createConnectionWithCount(int $count): Connection
	{
		$connection = $this->createMock(Connection::class);
		$connection->method('getDatabasePlatform')->willReturn(new PostgreSQLPlatform());
		$connection->method('quoteSingleIdentifier')->willReturnCallback(static fn (string $id): string => '"'.$id.'"');
		$connection->expects($this->once())->method('fetchOne')->willReturn($count);

		return $connection;
	}

	private function createGuard(
		string $role,
		Connection $connection,
		string $environment = 'prod',
		bool $allowTestBypass = false,
	): MultiSiteControlPlaneGuard {
		$mode = new RuntimeModeContext(applicationRole: $role);
		$resolver = new DatabaseTableNameResolver($connection, 'public');

		return new MultiSiteControlPlaneGuard($mode, $connection, $resolver, $environment, $allowTestBypass);
	}
}
