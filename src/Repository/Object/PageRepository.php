<?php

declare(strict_types=1);

namespace iikiti\CMS\Repository\Object;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Doctrine\Persistence\ManagerRegistry;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\Page;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\ObjectRepository;
use iikiti\CMS\Service\DatabaseCacheManager;

/**
 * Repository for page entities.
 *
 * @template-extends ObjectRepository<Page>
 */
class PageRepository extends ObjectRepository
{
	public function __construct(
		ManagerRegistry $registry,
		SiteRegistry $siteRegistry,
		DatabaseCacheManager $cacheManager,
		string $entityClass = Page::class,
		private readonly ?DatabaseTableNameResolver $tableNames = null,
	) {
		parent::__construct($registry, $siteRegistry, $cacheManager, $entityClass);
	}

	/**
	 * @return list<Page>
	 */
	public function findBySiteWithProperties(int $siteId): array
	{
		/** @var list<Page> */
		return $this->createQueryBuilder('p', null, ['filterBySite' => false, 'filterByPublished' => false])->
			leftJoin('p.properties', 'props')->
			addSelect('props')->
			where('p.site = :siteId')->
			setParameter('siteId', $siteId)->
			orderBy('p.position', \SortDirection::Ascending)->
			addOrderBy('p.id', \SortDirection::Ascending)->
			getQuery()->
			getResult();
	}

	/**
	 * Fetch a keyset-paginated batch of page sitemap metadata for a site without
	 * hydrating ORM entities or expanding Doctrine's UnitOfWork.
	 *
	 * @return list<array{id:int,slug:?string,settings:array<string,mixed>}>
	 */
	public function findSitemapBatchForSite(int $siteId, int $afterId, int $limit, bool $siteDefaultIsPublic = true): array
	{
		if ($siteId < 1 || $limit < 1) {
			return [];
		}

		$connection = $this->getEntityManager()->getConnection();
		$accessClause = $siteDefaultIsPublic ?
			"(sea.effective_mode IS NULL OR sea.effective_mode = 'public')" :
			"sea.effective_mode = 'public'";
		$sqlIds = sprintf(
			'SELECT o.id, o.page_path FROM object_lookup o LEFT JOIN section_effective_access sea ON sea.object_id = o.id WHERE o.site_id = :siteId AND o.type = :type AND (o.is_published IS NULL OR (o.is_published = true AND (o.unpublish_at IS NULL OR o.unpublish_at > CURRENT_TIMESTAMP))) AND %s AND o.id > :afterId ORDER BY o.id ASC LIMIT :limit',
			$accessClause,
		);
		$rawRows = $connection->fetchAllAssociative(
			null !== $this->tableNames ? $this->tableNames->qualifySql($sqlIds) : $sqlIds,
			[
				'siteId' => $siteId,
				'type' => 'page',
				'afterId' => $afterId,
				'limit' => $limit,
			],
			[
				'siteId' => ParameterType::INTEGER,
				'type' => ParameterType::STRING,
				'afterId' => ParameterType::INTEGER,
				'limit' => ParameterType::INTEGER,
			],
		);
		if ([] === $rawRows) {
			return [];
		}

		$ids = array_map(static fn (array $row): int => (int) $row['id'], $rawRows);
		$pathsById = [];
		foreach ($rawRows as $row) {
			$pathsById[(int) $row['id']] = is_string($row['page_path'] ?? null) && '' !== $row['page_path'] ? $row['page_path'] : null;
		}
		$sqlProps = 'SELECT object_id, name, value FROM object_properties WHERE object_id IN (:ids) AND name IN (:names) AND secret = false';
		$rows = $connection->fetchAllAssociative(
			null !== $this->tableNames ? $this->tableNames->qualifySql($sqlProps) : $sqlProps,
			[
				'ids' => $ids,
				'names' => ['slug', 'settings'],
			],
			[
				'ids' => ArrayParameterType::INTEGER,
				'names' => ArrayParameterType::STRING,
			],
		);

		$byId = [];
		foreach ($ids as $id) {
			$byId[$id] = ['id' => $id, 'slug' => $pathsById[$id] ?? null, 'settings' => []];
		}

		foreach ($rows as $row) {
			$objectId = (int) $row['object_id'];
			if (!isset($byId[$objectId])) {
				continue;
			}
			$rawValue = $row['value'];
			$decoded = is_string($rawValue) ? json_decode($rawValue, true) : $rawValue;
			if ('slug' === $row['name'] && is_string($decoded) && null === $byId[$objectId]['slug']) {
				$byId[$objectId]['slug'] = $decoded;
			} elseif ('settings' === $row['name'] && is_array($decoded)) {
				$byId[$objectId]['settings'] = $decoded;
			}
		}

		return array_values($byId);
	}

	/**
	 * Fetch a keyset-paginated batch of publicly routable page metadata (and
	 * optionally published block trees) for `/llms.txt` and `/llms-full.txt`
	 * without hydrating ORM entities.
	 *
	 * @return list<array{id:int,path:?string,title:mixed,settings:array<string,mixed>,blocks:mixed,localizedBlocks:mixed}>
	 */
	public function findPublicDiscoveryBatchForSite(
		int $siteId,
		int $afterId,
		int $limit,
		bool $siteDefaultIsPublic = true,
		bool $includeBlocks = false,
	): array {
		if ($siteId < 1 || $limit < 1) {
			return [];
		}

		$connection = $this->getEntityManager()->getConnection();
		$accessClause = $siteDefaultIsPublic ?
			"(sea.effective_mode IS NULL OR sea.effective_mode = 'public')" :
			"sea.effective_mode = 'public'";
		$sqlIds = sprintf(
			'SELECT o.id, o.page_path FROM object_lookup o LEFT JOIN section_effective_access sea ON sea.object_id = o.id WHERE o.site_id = :siteId AND o.type = :type AND (o.is_published IS NULL OR (o.is_published = true AND (o.unpublish_at IS NULL OR o.unpublish_at > CURRENT_TIMESTAMP))) AND %s AND o.id > :afterId ORDER BY o.id ASC LIMIT :limit',
			$accessClause,
		);
		$rawRows = $connection->fetchAllAssociative(
			null !== $this->tableNames ? $this->tableNames->qualifySql($sqlIds) : $sqlIds,
			[
				'siteId' => $siteId,
				'type' => 'page',
				'afterId' => $afterId,
				'limit' => $limit,
			],
			[
				'siteId' => ParameterType::INTEGER,
				'type' => ParameterType::STRING,
				'afterId' => ParameterType::INTEGER,
				'limit' => ParameterType::INTEGER,
			],
		);
		if ([] === $rawRows) {
			return [];
		}

		$ids = array_map(static fn (array $row): int => (int) $row['id'], $rawRows);
		$pathsById = [];
		foreach ($rawRows as $row) {
			$pathsById[(int) $row['id']] = is_string($row['page_path'] ?? null) && '' !== $row['page_path'] ? $row['page_path'] : null;
		}

		$propertyNames = ['slug', 'title', 'settings'];
		if ($includeBlocks) {
			$propertyNames[] = 'dynamic_blocks';
			$propertyNames[] = 'dynamic_blocks_locales';
		}

		$sqlProps = 'SELECT object_id, name, value FROM object_properties WHERE object_id IN (:ids) AND name IN (:names) AND secret = false';
		$rows = $connection->fetchAllAssociative(
			null !== $this->tableNames ? $this->tableNames->qualifySql($sqlProps) : $sqlProps,
			[
				'ids' => $ids,
				'names' => $propertyNames,
			],
			[
				'ids' => ArrayParameterType::INTEGER,
				'names' => ArrayParameterType::STRING,
			],
		);

		$byId = [];
		foreach ($ids as $id) {
			$byId[$id] = [
				'id' => $id,
				'path' => $pathsById[$id] ?? null,
				'title' => null,
				'settings' => [],
				'blocks' => null,
				'localizedBlocks' => null,
			];
		}

		foreach ($rows as $row) {
			$objectId = (int) $row['object_id'];
			if (!isset($byId[$objectId])) {
				continue;
			}
			$rawValue = $row['value'];
			$decoded = is_string($rawValue) ? json_decode($rawValue, true) : $rawValue;
			if ('slug' === $row['name'] && is_string($decoded) && null === $byId[$objectId]['path']) {
				$byId[$objectId]['path'] = $decoded;
			} elseif ('title' === $row['name']) {
				$byId[$objectId]['title'] = $decoded;
			} elseif ('settings' === $row['name'] && is_array($decoded)) {
				$byId[$objectId]['settings'] = $decoded;
			} elseif ('dynamic_blocks' === $row['name']) {
				$byId[$objectId]['blocks'] = $decoded;
			} elseif ('dynamic_blocks_locales' === $row['name']) {
				$byId[$objectId]['localizedBlocks'] = $decoded;
			}
		}

		return array_values($byId);
	}
}
