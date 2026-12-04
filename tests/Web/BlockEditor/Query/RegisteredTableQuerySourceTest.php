<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Web\BlockEditor\Query;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Result;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Query\DatabasePlatform\DatabasePlatformRegistry;
use iikiti\CMS\Query\DatabasePlatform\PostgreSQL\PostgreSQLPlatformStrategy;
use iikiti\CMS\Query\QueryBuilderFactory;
use iikiti\CMS\Query\Table\TableColumnDefinition;
use iikiti\CMS\Query\Table\TableDefinition;
use iikiti\CMS\Query\Table\TableRegistry;
use iikiti\CMS\Web\BlockEditor\Query\QueryDefinition;
use iikiti\CMS\Web\BlockEditor\Query\QueryFieldCatalog;
use iikiti\CMS\Web\BlockEditor\Query\RegisteredTableQuerySource;
use iikiti\CMS\Web\BlockEditor\Query\RegisteredTableRow;
use PHPUnit\Framework\TestCase;

final class RegisteredTableQuerySourceTest extends TestCase
{
	public function testRejectsUnregisteredOrNonOptInTablesAndRequiresSiteId(): void
	{
		$optIn = new TableDefinition(
			name: 'plugin_cards',
			owner: 'my-plugin',
			siteColumn: 'site_id',
			blockQueryEnabled: true,
			columns: [
				new TableColumnDefinition(name: 'id', type: 'bigint', selectable: true),
				new TableColumnDefinition(name: 'site_id', type: 'bigint', filterable: true),
				new TableColumnDefinition(name: 'title', type: 'string', selectable: true, filterable: true),
				new TableColumnDefinition(name: 'api_secret', type: 'string', selectable: true, sensitive: true),
			],
		);
		$nonOptIn = new TableDefinition(name: 'internal_table', owner: 'my-plugin');
		$registry = TableRegistry::fromDefinitions([$optIn, $nonOptIn]);

		$connection = self::createStub(Connection::class);
		$factory = new QueryBuilderFactory($connection, new DatabasePlatformRegistry(), true, $registry);
		$source = new RegisteredTableQuerySource($registry, $factory, new DatabaseTableNameResolver($connection, '', $registry));

		self::assertSame([], $source->execute(QueryDefinition::fromArray(['source' => 'table', 'objectType' => 'unknown_table']), 1));
		self::assertSame([], $source->execute(QueryDefinition::fromArray(['source' => 'table', 'objectType' => 'internal_table']), 1));
		// Mandatory site isolation: null siteId returns empty array for site-scoped table.
		self::assertSame([], $source->execute(QueryDefinition::fromArray(['source' => 'table', 'objectType' => 'plugin_cards']), null));

		$catalog = new QueryFieldCatalog(self::createStub(EntityManagerInterface::class), [], null, $registry);
		$fields = $catalog->fieldsForSource('table', 'plugin_cards');
		$keys = array_column($fields, 'key');
		self::assertSame(['id', 'title'], $keys);

		$row = new RegisteredTableRow('plugin_cards', ['id' => 7, 'title' => 'Hello', 'api_secret' => 'top-secret']);
		self::assertSame('Hello', $catalog->resolve($row, 'title'));
		self::assertNull($catalog->resolve($row, 'api_secret'));
		self::assertNull($catalog->resolve($row, 'site_id'));
	}

	public function testExecutesSchemaQualifiedQueryAndEscapesLikeWildcards(): void
	{
		$optIn = new TableDefinition(
			name: 'plugin_cards',
			owner: 'my-plugin',
			siteColumn: 'site_id',
			blockQueryEnabled: true,
			columns: [
				new TableColumnDefinition(name: 'id', type: 'bigint', selectable: true, sortable: true),
				new TableColumnDefinition(name: 'site_id', type: 'bigint', filterable: true),
				new TableColumnDefinition(name: 'title', type: 'string', selectable: true, filterable: true),
			],
		);
		$registry = TableRegistry::fromDefinitions([$optIn], 'iikiti_iikiti');

		$capturedSql = '';
		$capturedParams = [];
		$result = self::createStub(Result::class);
		$result->method('fetchAllAssociative')->willReturn([['id' => 1, 'title' => '100% Real_Deal']]);

		$connection = self::createStub(Connection::class);
		$connection->method('getDatabasePlatform')->willReturn(new PostgreSQLPlatform());
		$connection->method('executeQuery')->willReturnCallback(
			static function (string $sql, array $params) use (&$capturedSql, &$capturedParams, $result): Result {
				$capturedSql = $sql;
				$capturedParams = $params;

				return $result;
			},
		);

		$factory = new QueryBuilderFactory($connection, new DatabasePlatformRegistry([new PostgreSQLPlatformStrategy()], PostgreSQLPlatformStrategy::NAME), true, $registry);
		$source = new RegisteredTableQuerySource($registry, $factory, new DatabaseTableNameResolver($connection, 'iikiti_iikiti', $registry));

		$rows = $source->execute(QueryDefinition::fromArray([
			'source' => 'table',
			'objectType' => 'plugin_cards',
			'filters' => [
				['field' => 'title', 'op' => 'contains', 'value' => '100%_test'],
			],
			'orderBy' => [
				['field' => 'id', 'dir' => 'desc'],
			],
		]), 5);

		self::assertCount(1, $rows);
		self::assertSame('100% Real_Deal', $rows[0]->get('title'));
		self::assertStringContainsString('FROM iikiti_iikiti.plugin_cards t', $capturedSql);
		self::assertStringContainsString('ESCAPE', $capturedSql);
		self::assertContains('%100\\%\\_test%', $capturedParams);
	}
}
