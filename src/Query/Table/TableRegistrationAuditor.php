<?php

declare(strict_types=1);

namespace iikiti\CMS\Query\Table;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Verifies that every Doctrine ORM entity table and every non-partition
 * physical PostgreSQL table/view is registered in {@see TableRegistry}.
 */
final class TableRegistrationAuditor
{
	/** Infrastructure tables managed by Doctrine Migrations rather than CMS features. */
	private const IGNORED_INFRASTRUCTURE_TABLES = [
		'doctrine_migration_versions',
	];

	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		#[Autowire(service: 'doctrine.dbal.default_connection')]
		private readonly Connection $connection,
		private readonly TableRegistry $tableRegistry,
		#[Autowire('%env(DB_SCHEMA)%')]
		private readonly string $schema = '',
	) {
	}

	/**
	 * @return array{
	 *     unregisteredOrmTables: list<array{table: string, entity: string}>,
	 *     unregisteredDatabaseTables: list<array{schema: string, table: string}>
	 * }
	 */
	public function audit(): array
	{
		$unregisteredOrm = [];
		foreach ($this->entityManager->getMetadataFactory()->getAllMetadata() as $metadata) {
			if ($metadata->isMappedSuperclass) {
				continue;
			}
			$tableName = $metadata->getTableName();
			if (!$this->tableRegistry->has($tableName)) {
				$unregisteredOrm[] = [
					'table' => $tableName,
					'entity' => $metadata->getName(),
				];
			}
		}

		$unregisteredDb = [];
		$schemas = ['public'];
		if ('' !== trim($this->schema)) {
			$schemas[] = trim($this->schema);
		}

		$rows = $this->connection->fetchAllAssociative(
			'SELECT n.nspname AS schema_name, c.relname AS table_name '.
			'FROM pg_class c '.
			'JOIN pg_namespace n ON n.oid = c.relnamespace '.
			"WHERE n.nspname IN (?) AND c.relkind IN ('r', 'p', 'v', 'm') AND c.relispartition = false ".
			'ORDER BY n.nspname, c.relname',
			[$schemas],
			[\Doctrine\DBAL\ArrayParameterType::STRING],
		);

		foreach ($rows as $row) {
			$schemaName = (string) $row['schema_name'];
			$tableName = (string) $row['table_name'];
			if (in_array($tableName, self::IGNORED_INFRASTRUCTURE_TABLES, true)) {
				continue;
			}
			if (!$this->tableRegistry->has($schemaName.'.'.$tableName)) {
				$unregisteredDb[] = [
					'schema' => $schemaName,
					'table' => $tableName,
				];
			}
		}

		return [
			'unregisteredOrmTables' => $unregisteredOrm,
			'unregisteredDatabaseTables' => $unregisteredDb,
		];
	}
}
