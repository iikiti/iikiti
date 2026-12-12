<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Support\PhpUnit;

use Doctrine\DBAL\Connection;
use Doctrine\Migrations\DependencyFactory;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Kernel;
use iikiti\CMS\Tests\Support\TestPartitionManager;
use PHPUnit\Event\TestSuite\Started as TestSuiteStarted;
use PHPUnit\Event\TestSuite\StartedSubscriber as TestSuiteStartedSubscriber;
use PHPUnit\Runner\Extension\Extension;
use PHPUnit\Runner\Extension\Facade;
use PHPUnit\Runner\Extension\ParameterCollection;
use PHPUnit\TextUI\Configuration\Configuration;
use Psr\Container\ContainerInterface;

/**
 * Runs a single fail-closed hygiene prune before the integration test suite
 * begins. Skips quietly if the database is unreachable (sandboxed unit runs),
 * but throws if the database is reachable and does not match the test DB guard.
 */
final class TestDatabaseHygieneExtension implements Extension
{
	private bool $ran = false;

	public static function assertTestDatabaseName(string $appEnv, string $databaseName): void
	{
		if ('test' !== $appEnv) {
			throw new \RuntimeException(sprintf('Refusing to run test DB hygiene outside APP_ENV=test (got "%s").', $appEnv));
		}
		if (1 !== preg_match('/_test\d*$/', $databaseName)) {
			throw new \RuntimeException(sprintf('Refusing to run test DB hygiene on non-test database "%s" (expected suffix matching /_test\\d*$/).', $databaseName));
		}
	}

	/**
	 * @param list<string> $pendingVersions
	 */
	public static function assertMigrationsUpToDate(array $pendingVersions, string $databaseName): void
	{
		if ([] === $pendingVersions) {
			return;
		}

		$preview = implode(', ', array_slice($pendingVersions, 0, 5));
		$extra = count($pendingVersions) > 5 ? sprintf(' (+%d more)', count($pendingVersions) - 5) : '';

		throw new \RuntimeException(sprintf('Test database "%s" is behind by %d pending Doctrine migration(s): %s%s. Run "composer test:db:migrate" (or "composer test:db:reset") before running integration tests.', $databaseName, count($pendingVersions), $preview, $extra));
	}

	public function bootstrap(Configuration $configuration, Facade $facade, ParameterCollection $parameters): void
	{
		$facade->registerSubscriber(
			new class($this) implements TestSuiteStartedSubscriber {
				public function __construct(private readonly TestDatabaseHygieneExtension $extension)
				{
				}

				public function notify(TestSuiteStarted $event): void
				{
					$name = $event->testSuite()->name();
					if ('integration' !== $name && !str_contains($name, 'Tests\\Integration\\')) {
						return;
					}
					$this->extension->runOnce();
				}
			},
		);
	}

	public function runOnce(): void
	{
		if ($this->ran) {
			return;
		}
		$this->ran = true;

		$rawAppEnv = $_SERVER['APP_ENV'] ?? $_ENV['APP_ENV'] ?? getenv('APP_ENV');
		$appEnv = is_string($rawAppEnv) ? $rawAppEnv : '';
		$kernel = new Kernel('test', false);
		$kernel->boot();

		try {
			$container = $kernel->getContainer();
			$connection = $container->get('doctrine.dbal.default_connection');
			if (!$connection instanceof Connection) {
				return;
			}

			try {
				$dbName = (string) $connection->fetchOne('SELECT current_database()');
			} catch (\Throwable) {
				// Database unreachable (e.g. sandboxed unit-only run): skip quietly.
				return;
			}

			self::assertTestDatabaseName($appEnv, $dbName);

			$serviceContainer = $container->has('test.service_container') ? $container->get('test.service_container') : $container;
			if ($serviceContainer instanceof ContainerInterface && $serviceContainer->has('doctrine_migrations.dependency_factory')) {
				$factory = $serviceContainer->get('doctrine_migrations.dependency_factory');
				if ($factory instanceof DependencyFactory) {
					$pending = [];
					foreach ($factory->getMigrationStatusCalculator()->getNewMigrations()->getItems() as $migration) {
						$pending[] = (string) $migration->getVersion();
					}
					self::assertMigrationsUpToDate($pending, $dbName);
				}
			}

			$rawSchema = $_SERVER['DB_SCHEMA'] ?? $_ENV['DB_SCHEMA'] ?? getenv('DB_SCHEMA');
			$schema = is_string($rawSchema) && '' !== $rawSchema ? $rawSchema : 'iikiti_iikiti';
			$tables = new DatabaseTableNameResolver($connection, $schema);
			TestPartitionManager::pruneOrphanedTestPartitions($connection, $tables);
		} finally {
			$kernel->shutdown();
		}
	}
}
