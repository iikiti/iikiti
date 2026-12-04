<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Query;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use iikiti\CMS\Query\DatabasePlatform\DatabasePlatformStrategyInterface;
use iikiti\CMS\Query\DatabasePlatform\PostgreSQL\PostgreSQLPlatformStrategy;
use iikiti\CMS\Query\ExpressionBuilder;
use iikiti\CMS\Query\ParameterBag;
use iikiti\CMS\Query\PostgreSQLQueryBuilder;
use iikiti\CMS\Query\QueryBuilder;
use iikiti\CMS\Query\Table\TableDefinition;
use iikiti\CMS\Query\Table\TableRegistry;

/**
 * Shared helpers for query builder tests.
 *
 * A mocked connection backed by a real PostgreSQL platform is used so tests
 * exercise real SQL generation without requiring a live database.
 */
trait CreatesQueryBuilders
{
	private function createStrategy(): PostgreSQLPlatformStrategy
	{
		return new PostgreSQLPlatformStrategy();
	}

	private function createConnection(): Connection
	{
		$connection = self::createStub(Connection::class);
		$connection->method('getDatabasePlatform')->willReturn(new PostgreSQLPlatform());
		$connection->method('quote')->willReturnCallback(
			static fn (string $value): string => "'".str_replace("'", "''", $value)."'"
		);

		return $connection;
	}

	private function createExpressionBuilder(
		?DatabasePlatformStrategyInterface $strategy = null,
		?ParameterBag $parameters = null,
		?Connection $connection = null,
	): ExpressionBuilder {
		return new ExpressionBuilder(
			$connection ?? $this->createConnection(),
			$strategy ?? $this->createStrategy(),
			$parameters ?? new ParameterBag(),
		);
	}

	/**
	 * @param list<string> $extraTables
	 */
	private function createTestTableRegistry(array $extraTables = []): TableRegistry
	{
		$defaultTables = [
			'sites', 'users', 'pages', 'objects', 'object_lookup', 'object_properties',
			'plugin_registry', 'audit_log_entries', 'a', 'b', 'c', 'items', 'posts',
			'profiles', 'orders', 'logs', 'events', 'comments', 'tags', 'categories',
		];
		$definitions = [];
		foreach (array_unique([...$defaultTables, ...$extraTables]) as $name) {
			$definitions[] = new TableDefinition(name: $name);
		}

		return TableRegistry::fromDefinitions($definitions, 'public');
	}

	private function createQueryBuilder(
		bool $safetyEnabled = true,
		?DatabasePlatformStrategyInterface $strategy = null,
		?Connection $connection = null,
		?TableRegistry $tableRegistry = null,
	): PostgreSQLQueryBuilder {
		return new PostgreSQLQueryBuilder(
			$connection ?? $this->createConnection(),
			$strategy ?? $this->createStrategy(),
			$safetyEnabled,
			$tableRegistry ?? $this->createTestTableRegistry(),
		);
	}

	private function createGenericQueryBuilder(bool $safetyEnabled = true, ?TableRegistry $tableRegistry = null): QueryBuilder
	{
		return new QueryBuilder(
			$this->createConnection(),
			$this->createStrategy(),
			$safetyEnabled,
			$tableRegistry ?? $this->createTestTableRegistry(),
		);
	}
}
