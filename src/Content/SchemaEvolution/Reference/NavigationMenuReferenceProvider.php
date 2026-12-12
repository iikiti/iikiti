<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\SchemaEvolution\Reference;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\ContentTypeDefinition;

/**
 * Discovers navigation menus whose items target `CustomContentEntry` rows
 * belonging to a {@see ContentTypeDefinition}, using a direct SQL join on `objects`.
 */
final readonly class NavigationMenuReferenceProvider implements SchemaReferenceProviderInterface
{
	public const MAX_REFERENCES = 200;

	public function __construct(
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
	) {
	}

	#[\Override]
	public function getKey(): string
	{
		return 'navigation_menus';
	}

	#[\Override]
	public function findReferences(ContentTypeDefinition $ct, array $affectedFields = []): array
	{
		$objectsTable = $this->resolveObjectsTable();
		$ctSiteId = (int) $ct->getSiteId();
		$siteClause = $ctSiteId > 0 ? ' AND e.site_id = :siteId AND (mi.site_id = :siteId OR mi.site_id = 0)' : '';
		$params = ['slug' => $ct->getSlug()];
		if ($ctSiteId > 0) {
			$params['siteId'] = $ctSiteId;
		}

		try {
			$rows = $this->connection->fetchAllAssociative(
				sprintf(
					"SELECT mi.menu_item_menu_id AS menu_id, mi.site_id, COUNT(*) AS item_count
					 FROM %s mi
					 INNER JOIN %s e ON e.id = mi.menu_item_target_id
					 WHERE mi.type = 'navigationmenuitem'
					   AND mi.menu_item_target_type = 'customcontententry'
					   AND e.type = 'customcontententry'
					   AND e.cce_content_type_slug = :slug%s
					 GROUP BY mi.menu_item_menu_id, mi.site_id
					 ORDER BY mi.menu_item_menu_id ASC
					 LIMIT %d",
					$objectsTable,
					$objectsTable,
					$siteClause,
					self::MAX_REFERENCES + 1,
				),
				$params,
			);
		} catch (\Throwable) {
			return ['references' => [], 'truncated' => false, 'fieldReferenceCounts' => []];
		}

		$truncated = count($rows) > self::MAX_REFERENCES;
		$rows = array_slice($rows, 0, self::MAX_REFERENCES);
		$references = [];
		foreach ($rows as $row) {
			$references[] = [
				'contextType' => 'navigation_menu',
				'contextId' => (int) $row['menu_id'],
				'siteId' => (int) $row['site_id'],
				'itemCount' => (int) $row['item_count'],
				'fields' => [],
			];
		}

		return [
			'references' => $references,
			'truncated' => $truncated,
			'fieldReferenceCounts' => [],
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
