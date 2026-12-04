<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\BlockEditor\Query;

use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Query\Audit\QueryAuditListener;
use iikiti\CMS\Query\Identifier\Table;
use iikiti\CMS\Query\QueryBuilderFactory;
use iikiti\CMS\Query\Table\TableDefinition;
use iikiti\CMS\Query\Table\TableRegistry;
use iikiti\CMS\Transfer\SiteTransferCatalog;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Generic Block Editor query source backed by opt-in registered plugin tables
 * (`source: "table"`, `objectType: "<table_name>"`).
 *
 * Enforces mandatory site scoping (unless `allowGlobalBlockQuery` is explicitly
 * set on a global table) and strict column allowlisting for SELECT, WHERE, and
 * ORDER BY.
 */
final class RegisteredTableQuerySource implements QuerySourceInterface
{
	public function __construct(
		private readonly TableRegistry $tableRegistry,
		private readonly QueryBuilderFactory $queryBuilderFactory,
		private readonly DatabaseTableNameResolver $tableNames,
		#[Autowire(service: 'cache.database')]
		private readonly ?CacheItemPoolInterface $cache = null,
	) {
	}

	public function getName(): string
	{
		return 'table';
	}

	/**
	 * @return list<RegisteredTableRow>
	 */
	#[\Override]
	public function execute(QueryDefinition $definition, ?int $siteId): array
	{
		$tableName = $definition->getObjectType();
		if ('' === $tableName && isset($definition->data['table']) && is_string($definition->data['table'])) {
			$tableName = $definition->data['table'];
		}
		if ('' === $tableName) {
			return [];
		}

		$table = $this->tableRegistry->find($tableName);
		if (null === $table || !$table->blockQueryEnabled) {
			return [];
		}

		// Mandatory tenant isolation: site-scoped tables require a siteId.
		if (null !== $table->siteColumn && null === $siteId) {
			return [];
		}
		if (null === $table->siteColumn && !$table->allowGlobalBlockQuery) {
			return [];
		}

		$selectable = $this->selectableColumns($table);
		if ([] === $selectable) {
			return [];
		}

		if (null !== $this->cache) {
			$gen = $this->getGeneration($table->name);
			$cacheKey = 'iikiti_tbl_query_'.md5(serialize([
				$table->name,
				$definition->getFilters(),
				$definition->getOrderBy(),
				$definition->getLimit(),
				$siteId,
				$gen,
			]));
			$item = $this->cache->getItem($cacheKey);
			if ($item->isHit() && is_array($item->get())) {
				/** @var list<RegisteredTableRow> $cached */
				$cached = $item->get();

				return $cached;
			}

			$rows = $this->runQuery($table, $selectable, $definition, $siteId);
			$item->set($rows);
			$item->expiresAfter(300);
			$this->cache->save($item);

			return $rows;
		}

		return $this->runQuery($table, $selectable, $definition, $siteId);
	}

	/**
	 * @param list<string> $selectable
	 *
	 * @return list<RegisteredTableRow>
	 */
	private function runQuery(TableDefinition $table, array $selectable, QueryDefinition $definition, ?int $siteId): array
	{
		$qb = $this->queryBuilderFactory->create();
		$schema = $table->autoQualifySchema ? trim($this->tableNames->getSchema()) : '';
		$tableRef = new Table($table->name, '' !== $schema ? $schema : null);
		$qb->select(...$selectable)->from($tableRef, 't');

		if (null !== $table->siteColumn && null !== $siteId) {
			$qb->andWhere($qb->expr()->eq('t.'.$table->siteColumn, $siteId));
		}

		$filters = array_slice($definition->getFilters(), 0, 25);
		foreach ($filters as $filter) {
			$field = $filter['field'];
			$col = $table->getColumn($field);
			if (null === $col || !$col->filterable || $col->sensitive || SiteTransferCatalog::isSensitiveName($field)) {
				continue;
			}
			$qualifiedCol = 't.'.$field;
			$op = strtolower($filter['op']);
			$value = $filter['value'];

			match ($op) {
				'eq' => $qb->andWhere($qb->expr()->eq($qualifiedCol, $value)),
				'neq' => $qb->andWhere($qb->expr()->neq($qualifiedCol, $value)),
				'gt' => $qb->andWhere($qb->expr()->gt($qualifiedCol, $value)),
				'gte' => $qb->andWhere($qb->expr()->gte($qualifiedCol, $value)),
				'lt' => $qb->andWhere($qb->expr()->lt($qualifiedCol, $value)),
				'lte' => $qb->andWhere($qb->expr()->lte($qualifiedCol, $value)),
				'contains' => is_string($value) ? $qb->andWhere($qb->expr()->like($qualifiedCol, '%'.self::escapeLike($value).'%', '\\')) : null,
				'in' => is_array($value) && [] !== $value ? $qb->andWhere($qb->expr()->in($qualifiedCol, array_slice(array_values($value), 0, 100))) : null,
				'is_null' => $qb->andWhere($qb->expr()->isNull($qualifiedCol)),
				'is_not_null' => $qb->andWhere($qb->expr()->isNotNull($qualifiedCol)),
				default => null,
			};
		}

		foreach (array_slice($definition->getOrderBy(), 0, 5) as $order) {
			$field = $order['field'];
			$col = $table->getColumn($field);
			if (null === $col || !$col->sortable || $col->sensitive || SiteTransferCatalog::isSensitiveName($field)) {
				continue;
			}
			$qb->addOrderBy('t.'.$field, 'desc' === $order['dir'] ? 'DESC' : 'ASC');
		}

		$qb->setMaxResults($definition->getLimit());

		$rows = $qb->executeQuery()->fetchAllAssociative();
		$result = [];
		foreach ($rows as $row) {
			$filtered = [];
			foreach ($selectable as $colName) {
				if (array_key_exists($colName, $row)) {
					$filtered[$colName] = $row[$colName];
				}
			}
			$result[] = new RegisteredTableRow($table->name, $filtered);
		}

		return $result;
	}

	/**
	 * @return list<string>
	 */
	private function selectableColumns(TableDefinition $table): array
	{
		$cols = [];
		foreach ($table->getSelectableColumns() as $col) {
			if (!SiteTransferCatalog::isSensitiveName($col->name)) {
				$cols[] = $col->name;
			}
		}

		return $cols;
	}

	private static function escapeLike(string $value): string
	{
		return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
	}

	private function getGeneration(string $tableName): int
	{
		if (null === $this->cache) {
			return 1;
		}
		try {
			$item = $this->cache->getItem(QueryAuditListener::blockQueryGenerationCacheKey($tableName));

			return $item->isHit() && is_int($item->get()) ? $item->get() : 1;
		} catch (\Throwable) {
			return 1;
		}
	}
}
