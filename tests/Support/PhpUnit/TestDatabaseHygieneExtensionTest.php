<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Support\PhpUnit;

use PHPUnit\Framework\TestCase;

final class TestDatabaseHygieneExtensionTest extends TestCase
{
	public function testAllowsTestEnvWithTestDatabaseSuffix(): void
	{
		TestDatabaseHygieneExtension::assertTestDatabaseName('test', 'root_test');
		TestDatabaseHygieneExtension::assertTestDatabaseName('test', 'root_test1');
		TestDatabaseHygieneExtension::assertTestDatabaseName('test', 'iikiti_test42');
		$this->addToAssertionCount(1);
	}

	public function testThrowsWhenDatabaseNameDoesNotEndInTestSuffix(): void
	{
		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('non-test database "root"');

		TestDatabaseHygieneExtension::assertTestDatabaseName('test', 'root');
	}

	public function testThrowsWhenAppEnvIsNotTest(): void
	{
		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('outside APP_ENV=test');

		TestDatabaseHygieneExtension::assertTestDatabaseName('dev', 'root_test');
	}

	public function testAllowsUpToDateMigrations(): void
	{
		TestDatabaseHygieneExtension::assertMigrationsUpToDate([], 'root_test');
		$this->addToAssertionCount(1);
	}

	public function testThrowsWhenPendingMigrationsExist(): void
	{
		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('behind by 1 pending Doctrine migration(s): DoctrineMigrations\\Version20261212000000. Run "composer test:db:migrate"');

		TestDatabaseHygieneExtension::assertMigrationsUpToDate(['DoctrineMigrations\\Version20261212000000'], 'root_test');
	}
}
