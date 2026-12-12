<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\SchemaEvolution;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\ContentTypeDefinition;
use iikiti\CMS\Web\CustomContent\CustomContentEntryValidator;

/**
 * Counts entries per site, per-field non-empty/empty counts, and orphaned
 * property names for a {@see ContentTypeDefinition} in aggregated SQL queries.
 */
final readonly class EntryImpactCounter
{
	public function __construct(
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
	) {
	}

	/**
	 * @param list<string> $knownFieldNames
	 *
	 * @return array{
	 *   totalEntries: int,
	 *   entriesBySite: array<int, int>,
	 *   fieldCounts: array<string, array{present: int, nonEmpty: int, bySite: array<int, int>}>,
	 *   orphanProperties: array<string, int>
	 * }
	 */
	public function count(ContentTypeDefinition $definition, array $knownFieldNames): array
	{
		$slug = $definition->getSlug();
		$ctSiteId = (int) $definition->getSiteId();
		$siteClause = $ctSiteId > 0 ? ' AND o.site_id = :siteId' : '';
		$params = ['slug' => $slug];
		if ($ctSiteId > 0) {
			$params['siteId'] = $ctSiteId;
		}

		$objectsTable = $this->resolveObjectsTable();
		$propsTable = $this->tableNames->resolve('object_properties');

		// 1. Entry totals grouped by site_id.
		$siteRows = $this->connection->fetchAllAssociative(
			sprintf(
				"SELECT o.site_id, COUNT(*) AS cnt FROM %s o WHERE o.type = 'customcontententry' AND o.cce_content_type_slug = :slug%s GROUP BY o.site_id ORDER BY o.site_id ASC",
				$objectsTable,
				$siteClause,
			),
			$params,
		);

		$totalEntries = 0;
		$entriesBySite = [];
		foreach ($siteRows as $row) {
			$sid = (int) $row['site_id'];
			$cnt = (int) $row['cnt'];
			$entriesBySite[$sid] = $cnt;
			$totalEntries += $cnt;
		}

		if (0 === $totalEntries) {
			return [
				'totalEntries' => 0,
				'entriesBySite' => [],
				'fieldCounts' => [],
				'orphanProperties' => [],
			];
		}

		// 2. Aggregated property counts grouped by (site_id, name).
		$propRows = $this->connection->fetchAllAssociative(
			sprintf(
				"SELECT o.site_id, op.name, COUNT(*) AS present_cnt,
				        SUM(CASE WHEN op.value IS NOT NULL AND op.value::text NOT IN ('null', '\"\"', '[]', '{}') THEN 1 ELSE 0 END) AS non_empty_cnt
				 FROM %s o
				 INNER JOIN %s op ON op.object_id = o.id
				 WHERE o.type = 'customcontententry' AND o.cce_content_type_slug = :slug%s
				 GROUP BY o.site_id, op.name",
				$objectsTable,
				$propsTable,
				$siteClause,
			),
			$params,
		);

		$knownSet = array_fill_keys($knownFieldNames, true);
		$reservedSet = array_fill_keys(CustomContentEntryValidator::RESERVED_FIELD_NAMES, true);

		$fieldCounts = [];
		$orphanProperties = [];
		foreach ($propRows as $row) {
			$sid = (int) $row['site_id'];
			$name = (string) $row['name'];
			$present = (int) $row['present_cnt'];
			$nonEmpty = (int) $row['non_empty_cnt'];

			if (isset($reservedSet[$name])) {
				continue;
			}

			if (!isset($knownSet[$name])) {
				$orphanProperties[$name] = ($orphanProperties[$name] ?? 0) + $present;
				continue;
			}

			if (!isset($fieldCounts[$name])) {
				$fieldCounts[$name] = ['present' => 0, 'nonEmpty' => 0, 'bySite' => []];
			}
			$fieldCounts[$name]['present'] += $present;
			$fieldCounts[$name]['nonEmpty'] += $nonEmpty;
			$fieldCounts[$name]['bySite'][$sid] = ($fieldCounts[$name]['bySite'][$sid] ?? 0) + $present;
		}

		ksort($orphanProperties);

		return [
			'totalEntries' => $totalEntries,
			'entriesBySite' => $entriesBySite,
			'fieldCounts' => $fieldCounts,
			'orphanProperties' => $orphanProperties,
		];
	}

	private function resolveObjectsTable(): string
	{
		try {
			$table = $this->tableNames->resolve('objects');
			$this->connection->fetchOne(sprintf('SELECT 1 FROM %s LIMIT 0', $table));

			return $table;
		} catch (\Throwable) {
			return $this->tableNames->resolve('object_lookup');
		}
	}
}
