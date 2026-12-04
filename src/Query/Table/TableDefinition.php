<?php

declare(strict_types=1);

namespace iikiti\CMS\Query\Table;

use iikiti\CMS\Query\Identifier\Column;

/**
 * Complete metadata descriptor for a core or plugin-registered database table.
 */
final readonly class TableDefinition
{
	public string $label;
	public string $auditObjectType;

	/** @var array<string, TableColumnDefinition> */
	private array $columnsByName;

	/**
	 * @param list<string>                $primaryKeyColumns
	 * @param list<TableColumnDefinition> $columns
	 * @param list<TableForeignKey>       $foreignKeys
	 */
	public function __construct(
		public string $name,
		public string $owner = 'core',
		string $label = '',
		public array $primaryKeyColumns = ['id'],
		public bool $autoIncrementPrimaryKey = true,
		public ?string $entityClass = null,
		public TableExportPolicy $exportPolicy = TableExportPolicy::EXCLUDED,
		public ?string $siteColumn = null,
		public TableAuditPolicy $auditPolicy = TableAuditPolicy::ENABLED,
		string $auditObjectType = '',
		public bool $blockQueryEnabled = false,
		public bool $allowGlobalBlockQuery = false,
		public array $columns = [],
		public array $foreignKeys = [],
		public bool $autoQualifySchema = true,
	) {
		if (1 !== preg_match('/^[a-z][a-z0-9_]{0,62}$/', $name)) {
			throw new \InvalidArgumentException(sprintf('Invalid registered table name "%s": must match ^[a-z][a-z0-9_]{0,62}$.', $name));
		}
		if ('' === trim($owner)) {
			throw new \InvalidArgumentException(sprintf('Table "%s" must declare a non-empty owner.', $name));
		}

		foreach ($primaryKeyColumns as $pk) {
			Column::assertValid($pk);
			if (str_contains($pk, '.')) {
				throw new \InvalidArgumentException(sprintf('Primary key column "%s" on table "%s" must be unqualified.', $pk, $name));
			}
		}

		if (null !== $siteColumn) {
			Column::assertValid($siteColumn);
			if (str_contains($siteColumn, '.')) {
				throw new \InvalidArgumentException(sprintf('Site column "%s" on table "%s" must be unqualified.', $siteColumn, $name));
			}
		}

		$byName = [];
		foreach ($columns as $column) {
			if (isset($byName[$column->name])) {
				throw new \InvalidArgumentException(sprintf('Duplicate column "%s" declared on table "%s".', $column->name, $name));
			}
			$byName[$column->name] = $column;
		}
		$this->columnsByName = $byName;

		if (TableExportPolicy::SITE_SCOPED === $exportPolicy && (null === $siteColumn || '' === $siteColumn)) {
			throw new \InvalidArgumentException(sprintf('Table "%s" uses SITE_SCOPED export policy and must declare a siteColumn.', $name));
		}
		if (TableExportPolicy::EXCLUDED !== $exportPolicy) {
			if ([] === $columns) {
				throw new \InvalidArgumentException(sprintf('Exportable table "%s" must declare its columns.', $name));
			}
			if ([] === $primaryKeyColumns) {
				throw new \InvalidArgumentException(sprintf('Exportable table "%s" must declare primaryKeyColumns.', $name));
			}
		}
		if ($blockQueryEnabled) {
			if ([] === $columns) {
				throw new \InvalidArgumentException(sprintf('Block-queryable table "%s" must declare its columns.', $name));
			}
			if (null === $siteColumn && !$allowGlobalBlockQuery) {
				throw new \InvalidArgumentException(sprintf('Block-queryable table "%s" must declare a siteColumn or explicitly opt into allowGlobalBlockQuery.', $name));
			}
		}

		if ([] !== $byName) {
			if (null !== $siteColumn && !isset($byName[$siteColumn])) {
				throw new \InvalidArgumentException(sprintf('siteColumn "%s" is not declared in columns for table "%s".', $siteColumn, $name));
			}
			foreach ($foreignKeys as $fk) {
				if (!isset($byName[$fk->column])) {
					throw new \InvalidArgumentException(sprintf('Foreign key column "%s" is not declared in columns for table "%s".', $fk->column, $name));
				}
			}
		}

		$this->label = '' !== trim($label) ? $label : ucfirst(str_replace('_', ' ', $name));
		$resolvedAuditType = '' !== trim($auditObjectType) ?
			trim($auditObjectType) :
			(null !== $entityClass ? self::shortClassName($entityClass) : $name);
		if (strlen($resolvedAuditType) > 128) {
			throw new \InvalidArgumentException(sprintf('auditObjectType "%s" for table "%s" exceeds 128 characters.', $resolvedAuditType, $name));
		}
		$this->auditObjectType = $resolvedAuditType;
	}

	public function getSinglePrimaryKey(): ?string
	{
		return 1 === count($this->primaryKeyColumns) ? $this->primaryKeyColumns[0] : null;
	}

	public function getColumn(string $name): ?TableColumnDefinition
	{
		return $this->columnsByName[$name] ?? null;
	}

	public function isColumnSensitive(string $name): bool
	{
		return isset($this->columnsByName[$name]) && $this->columnsByName[$name]->sensitive;
	}

	/**
	 * @return list<TableColumnDefinition>
	 */
	public function getExportableColumns(): array
	{
		return array_values(array_filter(
			$this->columns,
			static fn (TableColumnDefinition $col): bool => $col->exportable && !$col->sensitive,
		));
	}

	/**
	 * @return list<TableColumnDefinition>
	 */
	public function getSelectableColumns(): array
	{
		return array_values(array_filter(
			$this->columns,
			static fn (TableColumnDefinition $col): bool => $col->selectable && !$col->sensitive,
		));
	}

	/**
	 * @return array<string, mixed>
	 */
	public function toArray(): array
	{
		return [
			'name' => $this->name,
			'owner' => $this->owner,
			'label' => $this->label,
			'primaryKeyColumns' => $this->primaryKeyColumns,
			'autoIncrementPrimaryKey' => $this->autoIncrementPrimaryKey,
			'entityClass' => $this->entityClass,
			'exportPolicy' => $this->exportPolicy->value,
			'siteColumn' => $this->siteColumn,
			'auditPolicy' => $this->auditPolicy->value,
			'auditObjectType' => $this->auditObjectType,
			'blockQueryEnabled' => $this->blockQueryEnabled,
			'allowGlobalBlockQuery' => $this->allowGlobalBlockQuery,
			'columns' => array_map(static fn (TableColumnDefinition $c): array => $c->toArray(), $this->columns),
			'foreignKeys' => array_map(static fn (TableForeignKey $fk): array => $fk->toArray(), $this->foreignKeys),
			'autoQualifySchema' => $this->autoQualifySchema,
		];
	}

	/**
	 * @param array<string, mixed> $data
	 */
	public static function fromArray(array $data): self
	{
		/** @var list<array{name: string, type: string, label: string, filterable: bool, sortable: bool, selectable: bool, sensitive: bool, exportable: bool}> $rawColumns */
		$rawColumns = $data['columns'] ?? [];
		/** @var list<array{column: string, targetType: string, nullable: bool}> $rawFks */
		$rawFks = $data['foreignKeys'] ?? [];
		/** @var list<string> $pkCols */
		$pkCols = $data['primaryKeyColumns'] ?? ['id'];

		return new self(
			name: (string) $data['name'],
			owner: (string) ($data['owner'] ?? 'core'),
			label: (string) ($data['label'] ?? ''),
			primaryKeyColumns: $pkCols,
			autoIncrementPrimaryKey: (bool) ($data['autoIncrementPrimaryKey'] ?? true),
			entityClass: isset($data['entityClass']) && is_string($data['entityClass']) ? $data['entityClass'] : null,
			exportPolicy: TableExportPolicy::from((string) ($data['exportPolicy'] ?? TableExportPolicy::EXCLUDED->value)),
			siteColumn: isset($data['siteColumn']) && is_string($data['siteColumn']) ? $data['siteColumn'] : null,
			auditPolicy: TableAuditPolicy::from((string) ($data['auditPolicy'] ?? TableAuditPolicy::ENABLED->value)),
			auditObjectType: (string) ($data['auditObjectType'] ?? ''),
			blockQueryEnabled: (bool) ($data['blockQueryEnabled'] ?? false),
			allowGlobalBlockQuery: (bool) ($data['allowGlobalBlockQuery'] ?? false),
			columns: array_map(TableColumnDefinition::fromArray(...), $rawColumns),
			foreignKeys: array_map(TableForeignKey::fromArray(...), $rawFks),
			autoQualifySchema: (bool) ($data['autoQualifySchema'] ?? true),
		);
	}

	private static function shortClassName(string $fqcn): string
	{
		$parts = explode('\\', $fqcn);

		return end($parts);
	}
}
