<?php

declare(strict_types=1);

namespace iikiti\Extension\Telemetry\Index;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Plugin\PluginRegistry;
use iikiti\CMS\Query\Table\TableRegistry;

/**
 * Maps database tables and `objects` STI columns to their owning core/plugin slug and tier.
 *
 * @phpstan-type OwnerDescriptor array{owner:string,tier:'core'|'first_party'|'third_party'|'unowned'}
 */
final class SchemaOwnerResolver
{
	/** @var array<string, OwnerDescriptor>|null */
	private ?array $objectColumnOwners = null;

	/** @var array<string, OwnerDescriptor>|null */
	private ?array $objectTypeOwners = null;

	public function __construct(
		private readonly ?TableRegistry $tableRegistry = null,
		private readonly ?PluginRegistry $pluginRegistry = null,
		private readonly ?EntityManagerInterface $entityManager = null,
	) {
	}

	/** @return OwnerDescriptor */
	public function resolveTable(string $table): array
	{
		if (null !== $this->tableRegistry && $this->tableRegistry->has($table)) {
			$owner = $this->tableRegistry->get($table)->owner;

			return $this->classifyOwner($owner);
		}

		return ['owner' => 'unowned', 'tier' => 'unowned'];
	}

	/** @return OwnerDescriptor */
	public function resolveColumn(string $table, string $column): array
	{
		if ('objects' === $table) {
			$map = $this->getObjectColumnOwners();
			if (isset($map[$column])) {
				return $map[$column];
			}
		}

		return $this->resolveTable($table);
	}

	/** @return OwnerDescriptor */
	public function resolveObjectTypeOwner(string $discriminator): array
	{
		$map = $this->getObjectTypeOwners();
		$lower = strtolower(trim($discriminator));

		return $map[$lower] ?? ['owner' => 'core', 'tier' => 'core'];
	}

	/**
	 * Resolves the primary owner for a query shape (for `objects`, checks STI columns
	 * and `object_types` discriminators so plugin-specific STI queries are attributed
	 * to the owning plugin rather than `core`).
	 *
	 * @param list<array{table:string,column:string,op:string,func?:string}> $wherePredicates
	 * @param list<string>                                                   $objectTypes
	 *
	 * @return OwnerDescriptor
	 */
	public function resolveShapeOwner(string $primaryTable, array $wherePredicates, array $objectTypes = []): array
	{
		if ('objects' === $primaryTable) {
			foreach ($wherePredicates as $pred) {
				if ('objects' !== $pred['table']) {
					continue;
				}
				$colOwner = $this->resolveColumn('objects', $pred['column']);
				if ('core' !== $colOwner['owner'] && 'unowned' !== $colOwner['owner']) {
					return $colOwner;
				}
			}

			foreach ($objectTypes as $disc) {
				$discOwner = $this->resolveObjectTypeOwner($disc);
				if ('core' !== $discOwner['owner'] && 'unowned' !== $discOwner['owner']) {
					return $discOwner;
				}
			}
		}

		return $this->resolveTable($primaryTable);
	}

	/** @return OwnerDescriptor */
	private function classifyOwner(string $owner): array
	{
		if ('core' === $owner) {
			return ['owner' => 'core', 'tier' => 'core'];
		}

		if (null !== $this->pluginRegistry && $this->pluginRegistry->has($owner)) {
			$manifest = $this->pluginRegistry->get($owner);

			return [
				'owner' => $owner,
				'tier' => $manifest->isFirstParty() ? 'first_party' : 'third_party',
			];
		}

		return ['owner' => $owner, 'tier' => 'third_party'];
	}

	/** @return array<string, OwnerDescriptor> */
	private function getObjectTypeOwners(): array
	{
		if (null !== $this->objectTypeOwners) {
			return $this->objectTypeOwners;
		}

		$map = [];
		if (null === $this->entityManager || null === $this->pluginRegistry) {
			return $this->objectTypeOwners = $map;
		}

		try {
			$rootMeta = $this->entityManager->getClassMetadata(DbObject::class);
			foreach ($rootMeta->discriminatorMap as $disc => $className) {
				$map[strtolower((string) $disc)] = $this->resolveClassOwner($className);
			}
		} catch (\Throwable) {
		}

		return $this->objectTypeOwners = $map;
	}

	/** @return array<string, OwnerDescriptor> */
	private function getObjectColumnOwners(): array
	{
		if (null !== $this->objectColumnOwners) {
			return $this->objectColumnOwners;
		}

		$map = [];
		if (null === $this->entityManager || null === $this->pluginRegistry) {
			return $this->objectColumnOwners = $map;
		}

		try {
			$rootMeta = $this->entityManager->getClassMetadata(DbObject::class);
			$rootCols = [];
			foreach ($rootMeta->fieldMappings as $mapping) {
				$rootCols[$mapping->columnName] = true;
			}
			foreach ($rootCols as $col => $_) {
				$map[$col] = ['owner' => 'core', 'tier' => 'core'];
			}

			foreach ($rootMeta->discriminatorMap as $className) {
				if (!class_exists($className)) {
					continue;
				}
				$subOwner = $this->resolveClassOwner($className);
				$subMeta = $this->entityManager->getClassMetadata($className);
				foreach ($subMeta->fieldMappings as $mapping) {
					$col = $mapping->columnName;
					if (!isset($rootCols[$col])) {
						$map[$col] = $subOwner;
					}
				}
			}
		} catch (\Throwable) {
			// Fall back gracefully when ORM metadata is unavailable.
		}

		return $this->objectColumnOwners = $map;
	}

	/** @return OwnerDescriptor */
	private function resolveClassOwner(string $className): array
	{
		if (null !== $this->pluginRegistry) {
			foreach ($this->pluginRegistry->getManifests() as $manifest) {
				$ns = rtrim($manifest->namespace, '\\').'\\';
				if (str_starts_with($className, $ns)) {
					return [
						'owner' => $manifest->slug,
						'tier' => $manifest->isFirstParty() ? 'first_party' : 'third_party',
					];
				}
			}
		}

		return ['owner' => 'core', 'tier' => 'core'];
	}
}
