<?php

declare(strict_types=1);

namespace iikiti\CMS\Query\Table;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Resolves tables created dynamically at runtime (e.g. per-index search tables).
 *
 * Consulted lazily by {@see TableRegistry} only when a table name is not present
 * in the compile-time static map.
 */
#[AutoconfigureTag('iikiti.query.dynamic_table_provider')]
interface DynamicTableProviderInterface
{
	public function findTable(string $tableName): ?TableDefinition;

	/**
	 * @return list<TableDefinition>
	 */
	public function getDynamicTables(): array;
}
