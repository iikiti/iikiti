<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Query;

use iikiti\CMS\Query\Exception\TableRegistrationException;
use iikiti\CMS\Query\Exception\UnregisteredTableException;
use iikiti\CMS\Query\Table\CoreTableProvider;
use iikiti\CMS\Query\Table\TableAuditPolicy;
use iikiti\CMS\Query\Table\TableColumnDefinition;
use iikiti\CMS\Query\Table\TableDefinition;
use iikiti\CMS\Query\Table\TableExportPolicy;
use iikiti\CMS\Query\Table\TableForeignKey;
use iikiti\CMS\Query\Table\TableRegistry;
use PHPUnit\Framework\TestCase;

final class TableRegistryTest extends TestCase
{
	use CreatesQueryBuilders;

	public function testCompileRejectsDuplicateTableNames(): void
	{
		$this->expectException(TableRegistrationException::class);

		TableRegistry::compile([
			['providerClass' => CoreTableProvider::class, 'definition' => new TableDefinition(name: 'widgets', owner: 'core')],
			['providerClass' => self::class, 'definition' => new TableDefinition(name: 'widgets', owner: 'my-plugin')],
		]);
	}

	public function testCompileRejectsNonCoreProviderClaimingCoreOwner(): void
	{
		$this->expectException(TableRegistrationException::class);

		TableRegistry::compile([
			['providerClass' => self::class, 'definition' => new TableDefinition(name: 'widgets', owner: 'core')],
		]);
	}

	public function testCompileTopologicallyOrdersExportableTables(): void
	{
		$parent = new TableDefinition(
			name: 'plugin_parents',
			owner: 'my-plugin',
			exportPolicy: TableExportPolicy::SITE_SCOPED,
			siteColumn: 'site_id',
			columns: [
				new TableColumnDefinition(name: 'id', type: 'bigint'),
				new TableColumnDefinition(name: 'site_id', type: 'bigint'),
			],
		);
		$child = new TableDefinition(
			name: 'plugin_children',
			owner: 'my-plugin',
			exportPolicy: TableExportPolicy::SITE_SCOPED,
			siteColumn: 'site_id',
			columns: [
				new TableColumnDefinition(name: 'id', type: 'bigint'),
				new TableColumnDefinition(name: 'site_id', type: 'bigint'),
				new TableColumnDefinition(name: 'parent_id', type: 'bigint'),
			],
			foreignKeys: [
				new TableForeignKey(column: 'parent_id', targetType: 'table:plugin_parents'),
			],
		);

		$registry = TableRegistry::fromDefinitions([$child, $parent]);
		$ordered = array_map(static fn (TableDefinition $d): string => $d->name, $registry->getExportableTables());

		self::assertSame(['plugin_parents', 'plugin_children'], $ordered);
	}

	public function testCompileRejectsForeignKeyCycle(): void
	{
		$a = new TableDefinition(
			name: 'cycle_a',
			owner: 'my-plugin',
			exportPolicy: TableExportPolicy::SITE_SCOPED,
			siteColumn: 'site_id',
			columns: [
				new TableColumnDefinition(name: 'id', type: 'bigint'),
				new TableColumnDefinition(name: 'site_id', type: 'bigint'),
				new TableColumnDefinition(name: 'b_id', type: 'bigint'),
			],
			foreignKeys: [new TableForeignKey(column: 'b_id', targetType: 'table:cycle_b')],
		);
		$b = new TableDefinition(
			name: 'cycle_b',
			owner: 'my-plugin',
			exportPolicy: TableExportPolicy::SITE_SCOPED,
			siteColumn: 'site_id',
			columns: [
				new TableColumnDefinition(name: 'id', type: 'bigint'),
				new TableColumnDefinition(name: 'site_id', type: 'bigint'),
				new TableColumnDefinition(name: 'a_id', type: 'bigint'),
			],
			foreignKeys: [new TableForeignKey(column: 'a_id', targetType: 'table:cycle_a')],
		);

		$this->expectException(TableRegistrationException::class);
		TableRegistry::fromDefinitions([$a, $b]);
	}

	public function testSchemaNormalizationAndFastPaths(): void
	{
		$table = new TableDefinition(
			name: 'plugin_items',
			owner: 'my-plugin',
			entityClass: 'MyPlugin\\Entity\\Item',
			siteColumn: 'site_id',
			auditPolicy: TableAuditPolicy::DISABLED,
			blockQueryEnabled: true,
			columns: [
				new TableColumnDefinition(name: 'id', type: 'bigint', selectable: true),
				new TableColumnDefinition(name: 'site_id', type: 'bigint'),
				new TableColumnDefinition(name: 'secret_token', type: 'string', selectable: true, sensitive: true),
			],
		);
		$registry = TableRegistry::fromDefinitions([$table], 'iikiti_iikiti');

		self::assertTrue($registry->has('plugin_items'));
		self::assertTrue($registry->has('iikiti_iikiti.plugin_items'));
		self::assertTrue($registry->has('public.plugin_items'));
		self::assertFalse($registry->has('evil_schema.plugin_items'));
		self::assertTrue($registry->isAuditDisabledByEntityClass('MyPlugin\\Entity\\Item'));
		self::assertTrue($registry->isBlockQueryEnabled('plugin_items'));
		self::assertNotNull($registry->getAutoQualifyRegex());

		$hydrated = $registry->get('plugin_items');
		$secretCol = $hydrated->getColumn('secret_token');
		self::assertNotNull($secretCol);
		self::assertFalse($secretCol->selectable);
		self::assertFalse($secretCol->exportable);
	}

	public function testQueryBuilderRejectsUnregisteredTable(): void
	{
		$registry = TableRegistry::fromDefinitions([new TableDefinition(name: 'allowed_table')]);
		$qb = $this->createQueryBuilder(tableRegistry: $registry);

		$this->expectException(UnregisteredTableException::class);
		$qb->select('id')->from('unregistered_table');
	}
}
