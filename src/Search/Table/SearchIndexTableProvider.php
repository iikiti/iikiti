<?php

declare(strict_types=1);

namespace iikiti\CMS\Search\Table;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Query\Table\DynamicTableProviderInterface;
use iikiti\CMS\Query\Table\TableAuditPolicy;
use iikiti\CMS\Query\Table\TableDefinition;
use iikiti\CMS\Query\Table\TableExportPolicy;
use iikiti\CMS\Search\Strategy\PostgreSQL\PostgreSQLSearchSqlHelper;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Resolves dynamically created PostgreSQL search index tables (`search_<slug>`)
 * from `search_indexes`, cached in `cache.app` to avoid per-request DB queries.
 */
final class SearchIndexTableProvider implements DynamicTableProviderInterface
{
	public const CACHE_KEY = 'iikiti.query.dynamic_tables.search_indexes';

	/** @var array<string, TableDefinition>|null */
	private ?array $memo = null;

	public function __construct(
		#[Autowire(service: 'doctrine.dbal.default_connection')]
		private readonly Connection $connection,
		#[Autowire(service: 'cache.app')]
		private readonly CacheItemPoolInterface $appCache,
		#[Autowire('%env(DB_SCHEMA)%')]
		private readonly string $schema = '',
		private readonly PostgreSQLSearchSqlHelper $sqlHelper = new PostgreSQLSearchSqlHelper(),
	) {
	}

	public function findTable(string $tableName): ?TableDefinition
	{
		if (!str_starts_with($tableName, 'search_')) {
			return null;
		}

		return $this->loadIndexTables()[$tableName] ?? null;
	}

	/**
	 * @return list<TableDefinition>
	 */
	public function getDynamicTables(): array
	{
		return array_values($this->loadIndexTables());
	}

	public function invalidateCache(): void
	{
		$this->memo = null;
		$this->appCache->deleteItem(self::CACHE_KEY);
	}

	public static function definitionForTable(string $unqualifiedTableName): TableDefinition
	{
		return new TableDefinition(
			name: $unqualifiedTableName,
			owner: 'core',
			label: 'Search Index ('.$unqualifiedTableName.')',
			primaryKeyColumns: ['object_type', 'object_id'],
			autoIncrementPrimaryKey: false,
			exportPolicy: TableExportPolicy::EXCLUDED,
			auditPolicy: TableAuditPolicy::DISABLED,
		);
	}

	/**
	 * @return array<string, TableDefinition>
	 */
	private function loadIndexTables(): array
	{
		if (null !== $this->memo) {
			return $this->memo;
		}

		$item = $this->appCache->getItem(self::CACHE_KEY);
		if ($item->isHit() && is_array($item->get())) {
			/** @var list<string> $cachedNames */
			$cachedNames = $item->get();
			$definitions = [];
			foreach ($cachedNames as $tableName) {
				$definitions[$tableName] = self::definitionForTable($tableName);
			}

			return $this->memo = $definitions;
		}

		$names = $this->fetchIndexTableNames();
		if (null === $names) {
			// Do not negative-cache transient DB failures.
			return [];
		}
		$item->set($names);
		$item->expiresAfter(3600);
		$this->appCache->save($item);

		$definitions = [];
		foreach ($names as $tableName) {
			$definitions[$tableName] = self::definitionForTable($tableName);
		}

		return $this->memo = $definitions;
	}

	/**
	 * @return list<string>|null null on transient DB failure so callers do not negative-cache
	 */
	private function fetchIndexTableNames(): ?array
	{
		try {
			$prefix = $this->sqlHelper->resolveSchemaPrefix($this->schema);
			$slugs = $this->connection->fetchFirstColumn(sprintf('SELECT slug FROM %ssearch_indexes', $prefix));
		} catch (\Throwable) {
			return null;
		}

		$names = [];
		foreach ($slugs as $slug) {
			if (!is_string($slug) || '' === $slug) {
				continue;
			}
			$sanitized = $this->sqlHelper->sanitizeIdentifier($slug);
			if ('' !== $sanitized) {
				$names[] = 'search_'.$sanitized;
			}
		}

		return array_values(array_unique($names));
	}
}
