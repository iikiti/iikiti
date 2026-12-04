<?php

declare(strict_types=1);

namespace iikiti\CMS\Query\Table;

use iikiti\CMS\Query\Exception\TableRegistrationException;
use iikiti\CMS\Query\Exception\UnregisteredTableException;
use iikiti\CMS\Query\Identifier\Table;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * Central registry of core and plugin-registered database tables.
 *
 * Static table metadata is compiled once at container build time by
 * {@see \iikiti\CMS\DependencyInjection\Compiler\TableRegistryCompilerPass}
 * into a plain PHP array so runtime checks ({@see has()},
 * {@see isAuditDisabledByEntityClass()}, {@see isBlockQueryEnabled()}) are O(1)
 * hash lookups with zero per-request object instantiation or regex validation.
 *
 * Full {@see TableDefinition} objects are hydrated lazily on demand.
 *
 * @phpstan-type CompiledTableData array{
 *     tables: array<string, array<string, mixed>>,
 *     byEntityClass: array<string, string>,
 *     auditDisabledEntities: array<string, true>,
 *     auditDisabledTables: array<string, true>,
 *     blockQueryEnabledTables: array<string, true>,
 *     exportOrder: list<string>,
 *     autoQualifyTables: list<string>,
 *     autoQualifyRegex: ?string
 * }
 */
final class TableRegistry
{
	/** @var array<string, array<string, mixed>> */
	private readonly array $compiledTables;

	/** @var array<string, string> entityClass => tableName */
	private readonly array $byEntityClass;

	/** @var array<string, true> */
	private readonly array $auditDisabledEntities;

	/** @var array<string, true> */
	private readonly array $auditDisabledTables;

	/** @var array<string, true> */
	private readonly array $blockQueryEnabledTables;

	/** @var list<string> */
	private readonly array $exportOrder;

	private readonly ?string $autoQualifyRegex;

	/** @var array<string, TableDefinition> lazily hydrated static definitions */
	private array $hydrated = [];

	/** @var array<string, TableDefinition> runtime-registered dynamic tables */
	private array $runtimeTables = [];

	/** @var array<string, TableDefinition|false> per-request cache of dynamic provider lookups */
	private array $dynamicLookupCache = [];

	/**
	 * @param CompiledTableData|array<string, mixed>  $compiledData
	 * @param iterable<DynamicTableProviderInterface> $dynamicProviders
	 */
	public function __construct(
		array $compiledData = [],
		#[AutowireIterator('iikiti.query.dynamic_table_provider')]
		private readonly iterable $dynamicProviders = [],
		#[Autowire('%env(DB_SCHEMA)%')]
		private readonly string $defaultSchema = '',
	) {
		/** @var array<string, array<string, mixed>> $tables */
		$tables = $compiledData['tables'] ?? [];
		/** @var array<string, string> $byEntity */
		$byEntity = $compiledData['byEntityClass'] ?? [];
		/** @var array<string, true> $auditDisabledEntities */
		$auditDisabledEntities = $compiledData['auditDisabledEntities'] ?? [];
		/** @var array<string, true> $auditDisabledTables */
		$auditDisabledTables = $compiledData['auditDisabledTables'] ?? [];
		/** @var array<string, true> $blockQueryEnabled */
		$blockQueryEnabled = $compiledData['blockQueryEnabledTables'] ?? [];
		/** @var list<string> $exportOrder */
		$exportOrder = $compiledData['exportOrder'] ?? [];

		$this->compiledTables = $tables;
		$this->byEntityClass = $byEntity;
		$this->auditDisabledEntities = $auditDisabledEntities;
		$this->auditDisabledTables = $auditDisabledTables;
		$this->blockQueryEnabledTables = $blockQueryEnabled;
		$this->exportOrder = $exportOrder;
		$this->autoQualifyRegex = isset($compiledData['autoQualifyRegex']) && is_string($compiledData['autoQualifyRegex']) ?
			$compiledData['autoQualifyRegex'] :
			null;
	}

	/**
	 * Build an in-memory registry directly from definitions (for unit tests or CLI tooling).
	 *
	 * @param list<TableDefinition>                   $definitions
	 * @param iterable<DynamicTableProviderInterface> $dynamicProviders
	 */
	public static function fromDefinitions(
		array $definitions,
		string $defaultSchema = '',
		iterable $dynamicProviders = [],
	): self {
		$entries = [];
		foreach ($definitions as $definition) {
			$entries[] = ['providerClass' => CoreTableProvider::class, 'definition' => $definition];
		}

		return new self(self::compile($entries), $dynamicProviders, $defaultSchema);
	}

	/**
	 * Validate and compile table definitions into an OPcache-friendly array.
	 *
	 * @param list<array{providerClass: string, definition: TableDefinition}> $entries
	 *
	 * @return CompiledTableData
	 */
	public static function compile(array $entries): array
	{
		/** @var array<string, TableDefinition> $byName */
		$byName = [];
		$tables = [];
		$byEntityClass = [];
		$auditDisabledEntities = [];
		$auditDisabledTables = [];
		$blockQueryEnabledTables = [];
		$autoQualifyTables = [];

		foreach ($entries as $entry) {
			$providerClass = $entry['providerClass'];
			$def = $entry['definition'];

			if ('core' === $def->owner && CoreTableProvider::class !== $providerClass) {
				throw TableRegistrationException::reservedCoreOwner($def->name, $providerClass);
			}
			if (isset($byName[$def->name])) {
				throw TableRegistrationException::duplicateTable($def->name, $byName[$def->name]->owner, $def->owner);
			}

			$byName[$def->name] = $def;
			$tables[$def->name] = $def->toArray();

			if (null !== $def->entityClass) {
				$byEntityClass[$def->entityClass] = $def->name;
				if (TableAuditPolicy::DISABLED === $def->auditPolicy) {
					$auditDisabledEntities[$def->entityClass] = true;
				}
			}
			if (TableAuditPolicy::DISABLED === $def->auditPolicy) {
				$auditDisabledTables[$def->name] = true;
			}
			if ($def->blockQueryEnabled) {
				$blockQueryEnabledTables[$def->name] = true;
			}
			if ($def->autoQualifySchema) {
				$autoQualifyTables[] = $def->name;
			}
		}

		$exportOrder = self::topologicalExportOrder($byName);
		$autoQualifyRegex = self::buildAutoQualifyRegex($autoQualifyTables);

		return [
			'tables' => $tables,
			'byEntityClass' => $byEntityClass,
			'auditDisabledEntities' => $auditDisabledEntities,
			'auditDisabledTables' => $auditDisabledTables,
			'blockQueryEnabledTables' => $blockQueryEnabledTables,
			'exportOrder' => $exportOrder,
			'autoQualifyTables' => $autoQualifyTables,
			'autoQualifyRegex' => $autoQualifyRegex,
		];
	}

	/**
	 * Register a table created dynamically at runtime in the current process.
	 */
	public function registerRuntime(TableDefinition $definition): void
	{
		if (isset($this->compiledTables[$definition->name])) {
			$existingOwner = (string) ($this->compiledTables[$definition->name]['owner'] ?? 'unknown');
			if ($existingOwner !== $definition->owner) {
				throw TableRegistrationException::duplicateTable($definition->name, $existingOwner, $definition->owner);
			}

			return;
		}

		$this->runtimeTables[$definition->name] = $definition;
		$this->dynamicLookupCache[$definition->name] = $definition;
	}

	/**
	 * Unregister a runtime-created table after it is dropped.
	 */
	public function unregisterRuntime(string $tableName): void
	{
		unset($this->runtimeTables[$tableName], $this->dynamicLookupCache[$tableName]);
	}

	public function has(string|Table $table): bool
	{
		try {
			$name = $this->normalizeTableName($table);
		} catch (UnregisteredTableException) {
			return false;
		}

		if (isset($this->compiledTables[$name]) || isset($this->runtimeTables[$name])) {
			return true;
		}

		return null !== $this->findDynamic($name);
	}

	public function get(string|Table $table): TableDefinition
	{
		$name = $this->normalizeTableName($table);
		$definition = $this->findNormalized($name);
		if (null === $definition) {
			throw UnregisteredTableException::forTable((string) $table);
		}

		return $definition;
	}

	public function find(string|Table $table): ?TableDefinition
	{
		try {
			$name = $this->normalizeTableName($table);
		} catch (UnregisteredTableException) {
			return null;
		}

		return $this->findNormalized($name);
	}

	public function findByEntityClass(string $entityClass): ?TableDefinition
	{
		$tableName = $this->byEntityClass[$entityClass] ?? null;
		if (null === $tableName) {
			return null;
		}

		return $this->hydrateStatic($tableName);
	}

	/**
	 * O(1) fast path for AuditSubscriber::onFlush().
	 */
	public function isAuditDisabledByEntityClass(string $entityClass): bool
	{
		return isset($this->auditDisabledEntities[$entityClass]);
	}

	/**
	 * O(1) fast path for QueryBuilder write audit hooks.
	 */
	public function isAuditDisabled(string|Table $table): bool
	{
		try {
			$name = $this->normalizeTableName($table);
		} catch (UnregisteredTableException) {
			return false;
		}

		if (isset($this->auditDisabledTables[$name])) {
			return true;
		}
		if (isset($this->runtimeTables[$name])) {
			return TableAuditPolicy::DISABLED === $this->runtimeTables[$name]->auditPolicy;
		}

		return false;
	}

	/**
	 * O(1) fast path for Block Editor cache generation invalidation.
	 */
	public function isBlockQueryEnabled(string|Table $table): bool
	{
		try {
			$name = $this->normalizeTableName($table);
		} catch (UnregisteredTableException) {
			return false;
		}

		if (isset($this->blockQueryEnabledTables[$name])) {
			return true;
		}
		if (isset($this->runtimeTables[$name])) {
			return $this->runtimeTables[$name]->blockQueryEnabled;
		}

		return false;
	}

	public function getAutoQualifyRegex(): ?string
	{
		return $this->autoQualifyRegex;
	}

	/**
	 * @return list<string>
	 */
	public function getTableNames(): array
	{
		$names = array_keys($this->compiledTables);
		foreach (array_keys($this->runtimeTables) as $name) {
			if (!isset($this->compiledTables[$name])) {
				$names[] = $name;
			}
		}

		return $names;
	}

	/**
	 * @return array<string, TableDefinition>
	 */
	public function all(): array
	{
		$all = [];
		foreach (array_keys($this->compiledTables) as $name) {
			$all[$name] = $this->hydrateStatic($name);
		}
		foreach ($this->runtimeTables as $name => $def) {
			$all[$name] ??= $def;
		}
		foreach ($this->dynamicProviders as $provider) {
			foreach ($provider->getDynamicTables() as $def) {
				$all[$def->name] ??= $def;
			}
		}

		return $all;
	}

	/**
	 * Exportable tables in topological FK dependency order (referenced tables first).
	 *
	 * @return list<TableDefinition>
	 */
	public function getExportableTables(): array
	{
		$result = [];
		foreach ($this->exportOrder as $name) {
			$result[] = $this->hydrateStatic($name);
		}

		return $result;
	}

	/**
	 * @return list<TableDefinition>
	 */
	public function getBlockQueryableTables(): array
	{
		$result = [];
		foreach (array_keys($this->blockQueryEnabledTables) as $name) {
			$result[] = $this->hydrateStatic($name);
		}

		return $result;
	}

	private function findNormalized(string $name): ?TableDefinition
	{
		if (isset($this->compiledTables[$name])) {
			return $this->hydrateStatic($name);
		}
		if (isset($this->runtimeTables[$name])) {
			return $this->runtimeTables[$name];
		}

		return $this->findDynamic($name);
	}

	private function hydrateStatic(string $name): TableDefinition
	{
		return $this->hydrated[$name] ??= TableDefinition::fromArray($this->compiledTables[$name]);
	}

	private function findDynamic(string $name): ?TableDefinition
	{
		if (array_key_exists($name, $this->dynamicLookupCache)) {
			$cached = $this->dynamicLookupCache[$name];

			return false === $cached ? null : $cached;
		}

		foreach ($this->dynamicProviders as $provider) {
			$found = $provider->findTable($name);
			if (null !== $found) {
				$this->dynamicLookupCache[$name] = $found;

				return $found;
			}
		}

		$this->dynamicLookupCache[$name] = false;

		return null;
	}

	private function normalizeTableName(string|Table $table): string
	{
		$raw = trim((string) $table);
		$unquoted = str_replace('"', '', $raw);
		if (!str_contains($unquoted, '.')) {
			return strtolower($unquoted);
		}

		$parts = explode('.', $unquoted);
		if (2 !== count($parts)) {
			throw UnregisteredTableException::forTable($raw);
		}
		[$schema, $name] = $parts;
		$allowedSchemas = ['public'];
		if ('' !== $this->defaultSchema) {
			$allowedSchemas[] = $this->defaultSchema;
		}
		if (!in_array($schema, $allowedSchemas, true)) {
			throw UnregisteredTableException::forUnknownSchema($raw, $schema);
		}

		return strtolower($name);
	}

	/**
	 * @param array<string, TableDefinition> $byName
	 *
	 * @return list<string>
	 */
	private static function topologicalExportOrder(array $byName): array
	{
		$exportable = [];
		foreach ($byName as $name => $def) {
			if (TableExportPolicy::EXCLUDED !== $def->exportPolicy) {
				$exportable[$name] = $def;
			}
		}

		$visited = [];
		$visiting = [];
		$ordered = [];

		$visit = static function (string $name) use (&$visit, &$visited, &$visiting, &$ordered, $exportable): void {
			if (isset($visited[$name])) {
				return;
			}
			if (isset($visiting[$name])) {
				throw TableRegistrationException::foreignKeyCycle($name);
			}
			$visiting[$name] = true;
			foreach ($exportable[$name]->foreignKeys as $fk) {
				$target = $fk->getTargetTableName();
				if (null !== $target && $target !== $name && isset($exportable[$target])) {
					$visit($target);
				}
			}
			unset($visiting[$name]);
			$visited[$name] = true;
			$ordered[] = $name;
		};

		foreach (array_keys($exportable) as $name) {
			$visit($name);
		}

		return $ordered;
	}

	/**
	 * @param list<string> $tableNames
	 */
	private static function buildAutoQualifyRegex(array $tableNames): ?string
	{
		if ([] === $tableNames) {
			return null;
		}

		// Sort longest-first so prefix names never shadow longer table names.
		usort($tableNames, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
		$alternation = implode('|', array_map(static fn (string $t): string => preg_quote($t, '/'), $tableNames));

		return '/(?<![A-Za-z0-9_.:"\'])('.$alternation.')(?=\s|\(|,|\)|;|$)/i';
	}
}
