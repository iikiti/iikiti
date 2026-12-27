<?php

declare(strict_types=1);

namespace iikiti\CMS\Transfer;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\AbstractDigitalAsset;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\ApiToken;
use iikiti\CMS\Entity\Object\Application;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\SiteGroup;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Entity\Object\UserGroup;
use iikiti\CMS\Entity\UnknownDbObject;
use iikiti\CMS\Query\Identifier\Table;
use iikiti\CMS\Query\QueryBuilderFactory;
use iikiti\CMS\Query\Table\TableDefinition;
use iikiti\CMS\Query\Table\TableExportPolicy;
use iikiti\CMS\Query\Table\TableRegistry;
use iikiti\CMS\Url\UriHelper;
use Symfony\Component\Uid\Uuid;

final class SiteTransferCatalog
{
	/** @var array<string,class-string<DbObject>> discriminator => class name */
	private array $typeMap = [];

	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly DatabaseTableNameResolver $tableNames,
		private readonly ?TableRegistry $tableRegistry = null,
		private readonly ?QueryBuilderFactory $queryBuilderFactory = null,
	) {
		$base = $entityManager->getClassMetadata(DbObject::class);
		$hasAssetGrants = $this->tableNames->hasAssetGrantTable();
		foreach ($base->discriminatorMap as $discriminator => $class) {
			if (DbObject::class === $class || !is_subclass_of($class, DbObject::class) || new \ReflectionClass($class)->isAbstract() || $this->isExcludedType($class)) {
				continue;
			}
			if (!$hasAssetGrants && is_subclass_of($class, AbstractDigitalAsset::class)) {
				continue;
			}
			$this->typeMap[(string) $discriminator] = $class;
		}
		if (isset($this->typeMap['reusableblock'])) {
			$reusable = $this->typeMap['reusableblock'];
			unset($this->typeMap['reusableblock']);
			$this->typeMap = ['reusableblock' => $reusable] + $this->typeMap;
		}
	}

	/** @return list<array{type:string,label:string,properties:list<string>,asset:bool,kind?:string,owner?:string,scope?:string}> */
	public function describe(int|string $siteId, bool $includeGlobal = false): array
	{
		$types = [];
		foreach ($this->typeMap as $discriminator => $class) {
			$isAsset = is_subclass_of($class, AbstractDigitalAsset::class);
			$sql = $isAsset ?
				' SELECT DISTINCT property.name FROM object_properties property INNER JOIN objects object ON object.id = property.object_id WHERE property.secret = FALSE AND object.type = :type AND (object.site_id = :site OR (object.type = :siteType AND object.id = :site) OR EXISTS (SELECT 1 FROM digital_asset_site_grants grant_site WHERE grant_site.asset_id = object.id AND grant_site.site_id = :site)) ORDER BY property.name' :
				' SELECT DISTINCT property.name FROM object_properties property INNER JOIN objects object ON object.id = property.object_id WHERE property.secret = FALSE AND object.type = :type AND (object.site_id = :site OR (object.type = :siteType AND object.id = :site)) ORDER BY property.name';
			$properties = $this->entityManager->getConnection()->fetchFirstColumn($this->sql($sql), ['type' => $discriminator, 'site' => $siteId, 'siteType' => 'site']);
			$properties = array_values(array_filter($properties, static fn (string $property): bool => !self::isSensitiveName($property)));
			$shortName = new \ReflectionClass($class)->getShortName();
			$types[] = [
				'type' => $class,
				'label' => $shortName,
				'properties' => $properties,
				'asset' => is_subclass_of($class, AbstractDigitalAsset::class),
			];
		}

		if (null !== $this->tableRegistry) {
			foreach ($this->tableRegistry->getExportableTables() as $table) {
				if (TableExportPolicy::GLOBAL === $table->exportPolicy && !$includeGlobal) {
					continue;
				}
				$columns = [];
				foreach ($table->getExportableColumns() as $col) {
					if (!self::isSensitiveName($col->name)) {
						$columns[] = $col->name;
					}
				}
				$types[] = [
					'type' => 'table:'.$table->name,
					'label' => $table->label,
					'properties' => $columns,
					'asset' => false,
					'kind' => 'table',
					'owner' => $table->owner,
					'scope' => $table->exportPolicy->value,
				];
			}
		}

		return $types;
	}

	/**
	 * @param list<string>               $classes
	 * @param array<string,list<string>> $propertySelection
	 *
	 * @return iterable<array<string,mixed>>
	 */
	public function records(int|string $siteId, array $classes, array $propertySelection): iterable
	{
		$tableTypes = [];
		$objectClasses = [];
		foreach ($classes as $type) {
			if (str_starts_with($type, 'table:')) {
				$tableTypes[] = substr($type, 6);
			} else {
				$objectClasses[] = $type;
			}
		}

		$discriminators = [];
		$classesByDiscriminator = [];
		foreach ($this->typeMap as $discriminator => $class) {
			if (in_array($class, $objectClasses, true)) {
				$discriminators[] = $discriminator;
				$classesByDiscriminator[$discriminator] = $class;
			}
		}
		if ([] === $discriminators && [] === $tableTypes) {
			throw new \InvalidArgumentException('At least one supported object type must be selected.');
		}
		$connection = $this->entityManager->getConnection();
		$hasIdentityTable = $this->hasObjectIdentityTable();
		$objectSelect = $hasIdentityTable ? 'object.*, identity.uuid AS uuid' : 'object.*';
		$identityJoin = $hasIdentityTable ? ' LEFT JOIN object_identity identity ON identity.id = object.id' : '';
		$siteDiscriminator = array_search(Site::class, $classesByDiscriminator, true);
		if (false !== $siteDiscriminator) {
			$siteRecord = $connection->fetchAssociative($this->sql('SELECT * FROM object_lookup WHERE id = :id AND type = :type'), ['id' => $siteId, 'type' => $siteDiscriminator]);
			if (is_array($siteRecord)) {
				$propertiesByObject = $this->loadProperties([(int) $siteRecord['id']]);
				yield $this->serializeRecord($siteRecord, Site::class, $siteId, $propertySelection, $propertiesByObject);
			}
			unset($classesByDiscriminator[$siteDiscriminator]);
			$discriminators = array_values(array_diff($discriminators, [$siteDiscriminator]));
		}
		if ([] !== $discriminators) {
			$assetDiscriminators = [];
			foreach ($classesByDiscriminator as $discriminator => $class) {
				if (is_subclass_of($class, AbstractDigitalAsset::class)) {
					$assetDiscriminators[] = $discriminator;
				}
			}

			// Export in parent-first dependency order so foreign/logical references exist before dependents.
			$priorityOrder = ['reusableblock', 'taxonomy', 'taxonomyterm', 'contenttypedefinition', 'page', 'customcontententry', 'navigationmenu', 'navigationmenuitem', 'template', 'shell'];
			$orderedBatches = [];
			$remaining = $discriminators;
			foreach ($priorityOrder as $priorityType) {
				if (in_array($priorityType, $remaining, true)) {
					$orderedBatches[] = [$priorityType];
					$remaining = array_values(array_diff($remaining, [$priorityType]));
				}
			}
			if ([] !== $remaining) {
				$orderedBatches[] = $remaining;
			}

			foreach ($orderedBatches as $batchDiscriminators) {
				$isTermBatch = 1 === count($batchDiscriminators) && 'taxonomyterm' === $batchDiscriminators[0];
				$isPageBatch = 1 === count($batchDiscriminators) && 'page' === $batchDiscriminators[0];
				$isMenuItemBatch = 1 === count($batchDiscriminators) && 'navigationmenuitem' === $batchDiscriminators[0];
				if ($isTermBatch || $isPageBatch || $isMenuItemBatch) {
					$parentCol = $isTermBatch ? 'term_parent_id' : ($isMenuItemBatch ? 'menu_item_parent_id' : 'page_parent_id');
					$typeName = $batchDiscriminators[0];
					$rows = $connection->executeQuery(
						$this->sql(sprintf(
							'WITH RECURSIVE tree AS ('.
							' SELECT id, 0 AS depth, ARRAY[id] AS path FROM objects WHERE type = ? AND site_id = ? AND (%1$s IS NULL OR %1$s = 0)'.
							' UNION ALL'.
							' SELECT c.id, tree.depth + 1, tree.path || c.id FROM objects c INNER JOIN tree ON c.%1$s = tree.id WHERE c.type = ? AND c.site_id = ? AND NOT (c.id = ANY(tree.path))'.
							') SELECT '.$objectSelect.' FROM objects object'.$identityJoin.' LEFT JOIN tree ON tree.id = object.id WHERE object.type = ? AND object.site_id = ? ORDER BY COALESCE(tree.depth, 999999) ASC, object.id ASC',
							$parentCol,
						)),
						[$typeName, $siteId, $typeName, $siteId, $typeName, $siteId],
						[\Doctrine\DBAL\ParameterType::STRING, \Doctrine\DBAL\ParameterType::STRING, \Doctrine\DBAL\ParameterType::STRING, \Doctrine\DBAL\ParameterType::STRING, \Doctrine\DBAL\ParameterType::STRING, \Doctrine\DBAL\ParameterType::STRING],
					)->fetchAllAssociative();
					$objectIds = array_map(static fn (array $row): int => (int) $row['id'], $rows);
					$propertiesByObject = $this->loadProperties($objectIds);
					$termsByObject = $this->loadTaxonomyTermIds($objectIds);
					foreach ($rows as $row) {
						$discriminator = (string) $row['type'];
						$class = $classesByDiscriminator[$discriminator] ?? null;
						if (null === $class) {
							continue;
						}
						yield $this->serializeRecord($row, $class, $siteId, $propertySelection, $propertiesByObject, $termsByObject);
					}
					continue;
				}
				$lastId = 0;
				do {
					if ([] === $assetDiscriminators) {
						$rows = $connection->executeQuery(
							$this->sql(' SELECT '.$objectSelect.' FROM objects object'.$identityJoin.' WHERE object.id > ? AND object.type IN (?) AND object.site_id = ? ORDER BY object.id ASC LIMIT 100'),
							[$lastId, $batchDiscriminators, $siteId],
							[\Doctrine\DBAL\ParameterType::INTEGER, ArrayParameterType::STRING, \Doctrine\DBAL\ParameterType::STRING],
						)->fetchAllAssociative();
					} else {
						$rows = $connection->executeQuery(
							$this->sql(' SELECT '.$objectSelect.' FROM objects object'.$identityJoin.' WHERE object.id > ? AND object.type IN (?) AND (object.site_id = ? OR (object.type IN (?) AND EXISTS (SELECT 1 FROM digital_asset_site_grants grant_site WHERE grant_site.asset_id = object.id AND grant_site.site_id = ?))) ORDER BY object.id ASC LIMIT 100'),
							[$lastId, $batchDiscriminators, $siteId, $assetDiscriminators, $siteId],
							[\Doctrine\DBAL\ParameterType::INTEGER, ArrayParameterType::STRING, \Doctrine\DBAL\ParameterType::STRING, ArrayParameterType::STRING, \Doctrine\DBAL\ParameterType::STRING],
						)->fetchAllAssociative();
					}
					if ([] === $rows) {
						break;
					}
					$lastId = (int) end($rows)['id'];
					$objectIds = array_map(static fn (array $row): int => (int) $row['id'], $rows);
					$propertiesByObject = $this->loadProperties($objectIds);
					$termsByObject = $this->loadTaxonomyTermIds($objectIds);

					foreach ($rows as $row) {
						$discriminator = (string) $row['type'];
						$class = $classesByDiscriminator[$discriminator] ?? null;
						if (null === $class) {
							continue;
						}
						yield $this->serializeRecord($row, $class, $siteId, $propertySelection, $propertiesByObject, $termsByObject);
					}
				} while (100 === count($rows));
			}
		}

		// Yield registered plugin tables in topological FK dependency order after DbObjects.
		if ([] !== $tableTypes && null !== $this->tableRegistry) {
			$selectedMap = array_fill_keys($tableTypes, true);
			foreach ($this->tableRegistry->getExportableTables() as $table) {
				if (!isset($selectedMap[$table->name])) {
					continue;
				}
				yield from $this->exportTableRows($table, $siteId, $propertySelection);
			}
		}
	}

	/**
	 * @param array<string,list<string>> $propertySelection
	 *
	 * @return iterable<array<string,mixed>>
	 */
	private function exportTableRows(TableDefinition $table, int|string $siteId, array $propertySelection): iterable
	{
		$pkCols = $table->primaryKeyColumns;
		if ([] === $pkCols) {
			return;
		}
		$typeKey = 'table:'.$table->name;
		$selectedCols = $propertySelection[$typeKey] ?? null;
		$exportableCols = [];
		foreach ($table->getExportableColumns() as $col) {
			if (self::isSensitiveName($col->name)) {
				continue;
			}
			if (null !== $selectedCols && !in_array($col->name, $selectedCols, true)) {
				continue;
			}
			$exportableCols[$col->name] = $col->type;
		}

		$schema = $table->autoQualifySchema ? trim($this->tableNames->getSchema()) : '';
		$tableRef = new Table($table->name, '' !== $schema ? $schema : null);
		$fallbackTableName = $table->autoQualifySchema ? $this->tableNames->resolve($table->name) : $table->name;
		$lastKey = null;

		do {
			if (null !== $this->queryBuilderFactory) {
				$qb = $this->queryBuilderFactory->create();
				$qb->select('*')->from($tableRef);
			} else {
				$qb = $this->entityManager->getConnection()->createQueryBuilder();
				$qb->select('*')->from($fallbackTableName);
			}

			if (TableExportPolicy::SITE_SCOPED === $table->exportPolicy && null !== $table->siteColumn) {
				$qb->andWhere(sprintf('%s = :siteId', $table->siteColumn))->
					setParameter('siteId', $siteId);
			}

			if (null !== $lastKey) {
				if (1 === count($pkCols)) {
					$qb->andWhere(sprintf('%s > :lastPk0', $pkCols[0]))->
						setParameter('lastPk0', $lastKey[0]);
				} else {
					$placeholders = [];
					foreach ($pkCols as $idx => $pkCol) {
						$param = 'lastPk'.$idx;
						$placeholders[] = ':'.$param;
						$qb->setParameter($param, $lastKey[$idx]);
					}
					$qb->andWhere(sprintf('(%s) > (%s)', implode(', ', $pkCols), implode(', ', $placeholders)));
				}
			}

			foreach ($pkCols as $pkCol) {
				$qb->addOrderBy($pkCol, 'ASC');
			}
			$qb->setMaxResults(100);

			$rows = $qb->executeQuery()->fetchAllAssociative();
			if ([] === $rows) {
				break;
			}

			$lastRow = end($rows);
			$lastKey = array_map(static fn (string $pkCol): mixed => $lastRow[$pkCol] ?? null, $pkCols);

			foreach ($rows as $row) {
				$sourceId = 1 === count($pkCols) ?
					(string) ($row[$pkCols[0]] ?? '') :
					json_encode(
						array_map(static fn (string $pkCol): mixed => $row[$pkCol] ?? null, $pkCols),
						JSON_THROW_ON_ERROR,
					);

				$fields = [];
				foreach ($exportableCols as $colName => $colType) {
					if (array_key_exists($colName, $row)) {
						$fields[$colName] = self::encodeField($row[$colName], $colType);
					}
				}

				yield [
					'recordKind' => 'table_row',
					'sourceId' => $sourceId,
					'type' => $typeKey,
					'table' => $table->name,
					'owner' => $table->owner,
					'siteId' => (string) $siteId,
					'fields' => $fields,
				];
			}
		} while (100 === count($rows));
	}

	/** @return array<string,string> class name or 'table:<name>' => discriminator/table name */
	public function getSupportedTypes(): array
	{
		$result = [];
		foreach ($this->typeMap as $discriminator => $class) {
			$result[$class] = $discriminator;
		}
		if (null !== $this->tableRegistry) {
			foreach ($this->tableRegistry->getExportableTables() as $table) {
				$result['table:'.$table->name] = $table->name;
			}
		}

		return $result;
	}

	public function isSupportedType(string $class): bool
	{
		return isset($this->getSupportedTypes()[$class]);
	}

	public function isGlobalTableType(string $type): bool
	{
		if (!str_starts_with($type, 'table:') || null === $this->tableRegistry) {
			return false;
		}
		$table = $this->tableRegistry->find(substr($type, 6));

		return null !== $table && TableExportPolicy::GLOBAL === $table->exportPolicy;
	}

	public function labelForType(string $type): string
	{
		if (str_starts_with($type, 'table:')) {
			$name = substr($type, 6);
			$table = $this->tableRegistry?->find($name);

			return null !== $table ? $table->label : $name;
		}
		if (class_exists($type)) {
			return new \ReflectionClass($type)->getShortName();
		}

		return $type;
	}

	public static function isSensitiveName(string $name): bool
	{
		return (bool) preg_match('/password|passwd|passphrase|token|secret|credential|private.?key|storage.?key|master.?key|wrapping.?key|signing.?key|encryption.?key|api.?key|salt|mfa|twofactor/i', $name);
	}

	private function isExcludedType(string $class): bool
	{
		return is_subclass_of($class, UnknownDbObject::class) ||
			in_array($class, [DbObject::class, User::class, ApiToken::class, UserGroup::class, SiteGroup::class, Application::class], true);
	}

	/** @param list<int> $objectIds
	 * @return array<string,array<string,mixed>>
	 */
	private function loadProperties(array $objectIds): array
	{
		if ([] === $objectIds) {
			return [];
		}
		$rows = $this->entityManager->getConnection()->executeQuery(
			$this->sql(' SELECT object_id, name, value FROM object_properties WHERE secret = FALSE AND object_id IN (?) ORDER BY object_id, name'),
			[$objectIds],
			[ArrayParameterType::INTEGER],
		)->fetchAllAssociative();
		$properties = [];
		foreach ($rows as $row) {
			$name = (string) $row['name'];
			if (!self::isSensitiveName($name)) {
				$properties[(string) $row['object_id']][$name] = self::decodeJson($row['value']);
			}
		}

		return $properties;
	}

	/**
	 * @param list<int> $objectIds
	 *
	 * @return array<string, list<string>>
	 */
	private function loadTaxonomyTermIds(array $objectIds): array
	{
		if ([] === $objectIds) {
			return [];
		}
		$rows = $this->entityManager->getConnection()->executeQuery(
			$this->sql('SELECT object_id, term_id FROM object_taxonomy_terms WHERE object_id IN (?) ORDER BY object_id, term_id'),
			[$objectIds],
			[ArrayParameterType::INTEGER],
		)->fetchAllAssociative();
		$terms = [];
		foreach ($rows as $row) {
			$terms[(string) $row['object_id']][] = (string) $row['term_id'];
		}

		return $terms;
	}

	/** @param class-string<DbObject> $class
	 * @param array<string,mixed>               $row
	 * @param array<string,list<string>>        $propertySelection
	 * @param array<string,array<string,mixed>> $propertiesByObject
	 * @param array<string,list<string>>        $termsByObject
	 *
	 * @return array<string,mixed>
	 */
	private function serializeRecord(array $row, string $class, int|string $siteId, array $propertySelection, array $propertiesByObject, array $termsByObject = []): array
	{
		$metadata = $this->entityManager->getClassMetadata($class);
		$fields = [];
		foreach ($metadata->fieldMappings as $field => $mapping) {
			if (in_array($field, ['id', 'uuid', 'site', 'creator_id'], true) || self::isSensitiveName($field)) {
				continue;
			}
			if (is_subclass_of($class, AbstractDigitalAsset::class) && 'externalUri' === $field) {
				continue;
			}
			$column = $mapping->columnName;
			if (array_key_exists($column, $row)) {
				$fields[$field] = self::encodeField($row[$column], $mapping->type);
			}
		}
		$properties = $propertiesByObject[(string) $row['id']] ?? [];
		if (array_key_exists($class, $propertySelection)) {
			$properties = array_intersect_key($properties, array_fill_keys($propertySelection[$class], true));
		}
		$record = ['sourceId' => (string) $row['id'], 'type' => $class, 'siteId' => (string) $siteId, 'fields' => $fields, 'properties' => $properties];
		if (isset($row['uuid']) && is_string($row['uuid']) && Uuid::isValid($row['uuid'])) {
			$record['uuid'] = strtolower($row['uuid']);
		}
		$termIds = $termsByObject[(string) $row['id']] ?? [];
		if ([] !== $termIds) {
			$record['taxonomyTermIds'] = $termIds;
		}
		if (is_subclass_of($class, AbstractDigitalAsset::class)) {
			$record['asset'] = [
				'id' => (string) $row['id'],
				'uploaded' => str_ends_with($class, '\\UploadedDigitalAsset'),
				'mimeType' => $row['asset_mime_type'] ?? 'application/octet-stream',
				'title' => $row['asset_title'] ?? '',
				'originalName' => $row['asset_original_name'] ?? null,
				'size' => isset($row['asset_size']) ? (int) $row['asset_size'] : null,
				'checksum' => $row['asset_checksum'] ?? null,
				'visibility' => $row['asset_visibility'] ?? 'private',
				'downloadPath' => '/api/admin/site-transfer/exports/{exportId}/assets/'.rawurlencode((string) $row['id']),
				'externalUri' => self::safeExternalUri($row['asset_external_uri'] ?? null),
			];
		}

		return $record;
	}

	private static function decodeJson(mixed $value): mixed
	{
		if (!is_string($value)) {
			return $value;
		}
		try {
			return json_decode($value, true, 512, JSON_THROW_ON_ERROR);
		} catch (\JsonException) {
			return $value;
		}
	}

	private static function safeExternalUri(mixed $value): ?string
	{
		if (!is_string($value) || null === UriHelper::parseAbsoluteAuthorityUrl($value, ['https'], allowCredentials: false, allowQuery: false, allowFragment: false)) {
			return null;
		}

		return $value;
	}

	private static function encodeField(mixed $value, string $type): mixed
	{
		if (null === $value) {
			return null;
		}
		if (str_contains($type, 'datetime') || str_contains($type, 'date')) {
			return $value instanceof \DateTimeInterface ? $value->format(DATE_ATOM) : new \DateTimeImmutable((string) $value)->format(DATE_ATOM);
		}
		if (Types::JSON === $type) {
			return self::decodeJson($value);
		}
		if (Types::BOOLEAN === $type) {
			return (bool) $value;
		}

		return $value;
	}

	private function hasObjectIdentityTable(): bool
	{
		try {
			return $this->entityManager->getConnection()->createSchemaManager()->tablesExist(['object_identity']);
		} catch (\Throwable) {
			return false;
		}
	}

	private function sql(string $sql): string
	{
		return $this->tableNames->qualifySql($sql);
	}
}
