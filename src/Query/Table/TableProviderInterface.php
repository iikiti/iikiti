<?php

declare(strict_types=1);

namespace iikiti\CMS\Query\Table;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Compile-time provider for core and plugin database table definitions.
 *
 * Implementations are discovered by {@see \iikiti\CMS\DependencyInjection\Compiler\TableRegistryCompilerPass}
 * and invoked once at container build time so runtime requests incur zero
 * registration or validation overhead.
 */
#[AutoconfigureTag('iikiti.query.table_provider')]
interface TableProviderInterface
{
	/**
	 * @return list<TableDefinition>
	 */
	public static function getTables(): array;
}
