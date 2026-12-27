<?php

declare(strict_types=1);

namespace iikiti\CMS\Transfer\Identity;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\ContentRelease;
use iikiti\CMS\Entity\Object\ContentTypeDefinition;
use iikiti\CMS\Entity\Object\ReusableBlock;
use iikiti\CMS\Entity\Object\Taxonomy;
use iikiti\CMS\Entity\Object\TaxonomyTerm;
use iikiti\CMS\Entity\Pipeline\Pipeline;
use iikiti\CMS\Entity\Workflow\WorkflowDefinition;
use Symfony\Component\Uid\Uuid;

/**
 * Batch-resolves cross-environment object UUIDs and natural keys to local database IDs
 * without N+1 queries.
 */
final class EntityKeyResolver
{
	/** @var array<class-string, array{discriminator: string, column: string, siteScoped: bool}> */
	private const OBJECT_NATURAL_KEYS = [
		ContentTypeDefinition::class => ['discriminator' => 'contenttypedefinition', 'column' => 'ct_slug', 'siteScoped' => false],
		ReusableBlock::class => ['discriminator' => 'reusableblock', 'column' => 'reusable_slug', 'siteScoped' => false],
		Taxonomy::class => ['discriminator' => 'taxonomy', 'column' => 'taxonomy_slug', 'siteScoped' => false],
		TaxonomyTerm::class => ['discriminator' => 'taxonomyterm', 'column' => 'term_path', 'siteScoped' => false],
		ContentRelease::class => ['discriminator' => 'contentrelease', 'column' => 'release_slug', 'siteScoped' => true],
	];

	public function __construct(
		private readonly Connection $connection,
		private readonly DatabaseTableNameResolver $tableNames,
	) {
	}

	/**
	 * Resolves a batch of UUIDs to local `object_lookup` identities in a single query.
	 *
	 * @param list<string> $uuids
	 *
	 * @return array<string, array{id: int, type: string, siteId: int}> keyed by lowercase canonical UUID
	 */
	public function resolveObjectsByUuids(array $uuids, ?string $expectedDiscriminator = null): array
	{
		$normalized = [];
		foreach ($uuids as $uuid) {
			$candidate = strtolower(trim($uuid));
			if (Uuid::isValid($candidate)) {
				$normalized[$candidate] = true;
			}
		}
		if ([] === $normalized) {
			return [];
		}

		$uuidList = array_keys($normalized);
		$params = [$uuidList];
		$types = [ArrayParameterType::STRING];
		$sql = 'SELECT id, uuid, type, site_id FROM '.$this->table('object_lookup').' WHERE uuid IN (?)';
		if (null !== $expectedDiscriminator && '' !== $expectedDiscriminator) {
			$sql .= ' AND type = ?';
			$params[] = $expectedDiscriminator;
			$types[] = ParameterType::STRING;
		}

		$rows = $this->connection->executeQuery($sql, $params, $types)->fetchAllAssociative();
		$resolved = [];
		foreach ($rows as $row) {
			$rowUuid = strtolower((string) $row['uuid']);
			$resolved[$rowUuid] = [
				'id' => (int) $row['id'],
				'type' => (string) $row['type'],
				'siteId' => (int) $row['site_id'],
			];
		}

		return $resolved;
	}

	/**
	 * Resolves a batch of natural keys for supported DbObject and standalone types.
	 *
	 * Supported `$type` values:
	 * - `ContentTypeDefinition::class` (`ct_slug`)
	 * - `ReusableBlock::class` (`reusable_slug`)
	 * - `Taxonomy::class` (`taxonomy_slug`)
	 * - `TaxonomyTerm::class` (`term_path`)
	 * - `ContentRelease::class` (`release_slug`, scoped by `$siteId`)
	 * - `WorkflowDefinition::class` (`owner_type/owner_key/workflow_key`)
	 * - `Pipeline::class` (`slug`, scoped by `$siteId` where `0` is global)
	 *
	 * @param list<string> $keys
	 *
	 * @return array<string, int> keyed by natural key
	 */
	public function resolveNaturalKeys(string $type, array $keys, ?int $siteId = null): array
	{
		$uniqueKeys = [];
		foreach ($keys as $key) {
			$trimmed = trim($key);
			if ('' !== $trimmed) {
				$uniqueKeys[$trimmed] = true;
			}
		}
		if ([] === $uniqueKeys) {
			return [];
		}
		$keyList = array_keys($uniqueKeys);

		if (isset(self::OBJECT_NATURAL_KEYS[$type])) {
			$spec = self::OBJECT_NATURAL_KEYS[$type];
			$params = [$spec['discriminator'], $keyList];
			$types = [ParameterType::STRING, ArrayParameterType::STRING];
			$sql = sprintf(
				'SELECT id, %s AS natural_key FROM %s WHERE type = ? AND %s IN (?)',
				$spec['column'],
				$this->table('object_lookup'),
				$spec['column'],
			);
			if ($spec['siteScoped'] && null !== $siteId) {
				$sql .= ' AND site_id = ?';
				$params[] = $siteId;
				$types[] = ParameterType::INTEGER;
			}

			$rows = $this->connection->executeQuery($sql, $params, $types)->fetchAllAssociative();

			return $this->mapKeyRows($rows);
		}

		if (Pipeline::class === $type) {
			$effectiveSiteId = $siteId ?? 0;
			$rows = $this->connection->executeQuery(
				'SELECT id, slug AS natural_key FROM '.$this->table('pipelines').' WHERE site_id = ? AND slug IN (?)',
				[$effectiveSiteId, $keyList],
				[ParameterType::INTEGER, ArrayParameterType::STRING],
			)->fetchAllAssociative();

			return $this->mapKeyRows($rows);
		}

		if (WorkflowDefinition::class === $type) {
			return $this->resolveWorkflowDefinitionKeys($keyList);
		}

		throw new \InvalidArgumentException(sprintf('Type "%s" does not support natural-key resolution.', $type));
	}

	/**
	 * @param list<string> $keys `owner_type/owner_key/workflow_key` triples
	 *
	 * @return array<string, int>
	 */
	private function resolveWorkflowDefinitionKeys(array $keys): array
	{
		$triples = [];
		foreach ($keys as $key) {
			$parts = explode('/', $key, 3);
			if (3 !== count($parts) || '' === $parts[0] || '' === $parts[2]) {
				continue;
			}
			$triples[] = $parts;
		}
		if ([] === $triples) {
			return [];
		}

		$clauses = [];
		$params = [];
		$types = [];
		foreach ($triples as [$ownerType, $ownerKey, $workflowKey]) {
			$clauses[] = '(owner_type = ? AND owner_key = ? AND workflow_key = ?)';
			$params[] = $ownerType;
			$params[] = $ownerKey;
			$params[] = $workflowKey;
			$types[] = ParameterType::STRING;
			$types[] = ParameterType::STRING;
			$types[] = ParameterType::STRING;
		}

		$rows = $this->connection->executeQuery(
			'SELECT id, owner_type, owner_key, workflow_key FROM '.$this->table('workflow_definitions').' WHERE '.implode(' OR ', $clauses),
			$params,
			$types,
		)->fetchAllAssociative();

		$resolved = [];
		foreach ($rows as $row) {
			$key = sprintf('%s/%s/%s', (string) $row['owner_type'], (string) $row['owner_key'], (string) $row['workflow_key']);
			$resolved[$key] = (int) $row['id'];
		}

		return $resolved;
	}

	/**
	 * @param list<array<string,mixed>> $rows
	 *
	 * @return array<string, int>
	 */
	private function mapKeyRows(array $rows): array
	{
		$resolved = [];
		foreach ($rows as $row) {
			$resolved[(string) $row['natural_key']] = (int) $row['id'];
		}

		return $resolved;
	}

	private function table(string $name): string
	{
		return $this->tableNames->resolve($name);
	}
}
