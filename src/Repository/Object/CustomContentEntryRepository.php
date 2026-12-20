<?php

declare(strict_types=1);

namespace iikiti\CMS\Repository\Object;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Doctrine\Persistence\ManagerRegistry;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\CustomContentEntry;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\ObjectRepository;
use iikiti\CMS\Service\DatabaseCacheManager;

/**
 * @template-extends ObjectRepository<CustomContentEntry>
 */
class CustomContentEntryRepository extends ObjectRepository
{
	public function __construct(
		ManagerRegistry $registry,
		SiteRegistry $siteRegistry,
		DatabaseCacheManager $cacheManager,
		string $entityClass = CustomContentEntry::class,
		private readonly ?DatabaseTableNameResolver $tableNames = null,
	) {
		parent::__construct($registry, $siteRegistry, $cacheManager, $entityClass);
	}

	/** @return list<CustomContentEntry> */
	public function findByContentTypeSlug(string $slug, int $siteId): array
	{
		/** @var list<CustomContentEntry> */
		return $this->createQueryBuilder('e', null, ['filterBySite' => false, 'filterByPublished' => false])->
			leftJoin('e.properties', 'props')->
			addSelect('props')->
			where('e.contentTypeSlug = :slug')->
			andWhere('e.site = :siteId')->
			setParameter('slug', $slug)->
			setParameter('siteId', $siteId)->
			orderBy('e.id', \SortDirection::Descending)->
			getQuery()->
			getResult();
	}

	/**
	 * Batch-loads only the requested entry slugs for a content type on a site.
	 *
	 * @param list<string> $slugs
	 *
	 * @return list<CustomContentEntry>
	 */
	public function findByContentTypeAndSlugs(string $typeSlug, array $slugs, int $siteId): array
	{
		$normalized = array_values(array_unique(array_filter(array_map(static fn (string $s): string => strtolower(trim($s)), $slugs), static fn (string $s): bool => '' !== $s)));
		if ($siteId < 1 || [] === $normalized) {
			return [];
		}

		/** @var list<CustomContentEntry> */
		return $this->createQueryBuilder('e', null, ['filterBySite' => false, 'filterByPublished' => false])->
			leftJoin('e.properties', 'props')->
			addSelect('props')->
			where('e.contentTypeSlug = :slug')->
			andWhere('e.site = :siteId')->
			andWhere('LOWER(e.slug) IN (:entrySlugs)')->
			setParameter('slug', $typeSlug)->
			setParameter('siteId', $siteId)->
			setParameter('entrySlugs', $normalized)->
			getQuery()->
			getResult();
	}

	/**
	 * Fetch a keyset-paginated batch of publicly routable custom content entries
	 * with strictly allowlisted non-secret properties for `/llms.txt` and
	 * `/llms-full.txt` without hydrating ORM entities.
	 *
	 * @param list<string> $allowedPropertyNames
	 *
	 * @return list<array{id:int,contentTypeSlug:string,path:string,title:mixed,settings:array<string,mixed>,properties:array<string,mixed>,blocks:mixed,localizedBlocks:mixed}>
	 */
	public function findPublicDiscoveryBatchForSite(
		int $siteId,
		int $afterId,
		int $limit,
		bool $siteDefaultIsPublic = true,
		array $allowedPropertyNames = [],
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
			"SELECT o.id, o.cce_content_type_slug, o.cce_path FROM object_lookup o LEFT JOIN section_effective_access sea ON sea.object_id = o.id WHERE o.site_id = :siteId AND o.type = :type AND o.cce_path IS NOT NULL AND o.cce_path <> '' AND (o.is_published IS NULL OR (o.is_published = true AND (o.unpublish_at IS NULL OR o.unpublish_at > CURRENT_TIMESTAMP))) AND %s AND o.id > :afterId ORDER BY o.id ASC LIMIT :limit",
			$accessClause,
		);
		$rawRows = $connection->fetchAllAssociative(
			null !== $this->tableNames ? $this->tableNames->qualifySql($sqlIds) : $sqlIds,
			[
				'siteId' => $siteId,
				'type' => 'customcontententry',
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

		$ids = [];
		$byId = [];
		foreach ($rawRows as $row) {
			$id = (int) $row['id'];
			$path = is_string($row['cce_path'] ?? null) ? trim($row['cce_path']) : '';
			$typeSlug = is_string($row['cce_content_type_slug'] ?? null) ? trim($row['cce_content_type_slug']) : '';
			if ('' === $path || '' === $typeSlug) {
				continue;
			}
			$ids[] = $id;
			$byId[$id] = [
				'id' => $id,
				'contentTypeSlug' => $typeSlug,
				'path' => $path,
				'title' => null,
				'settings' => [],
				'properties' => [],
				'blocks' => null,
				'localizedBlocks' => null,
			];
		}

		if ([] === $ids) {
			return [];
		}

		$allowedSet = [];
		$propertyNames = ['title', 'settings'];
		foreach ($allowedPropertyNames as $name) {
			if ('' !== $name && !in_array($name, ['title', 'settings', 'dynamic_blocks', 'dynamic_blocks_locales'], true)) {
				$allowedSet[$name] = true;
				$propertyNames[] = $name;
			}
		}
		if ($includeBlocks) {
			$propertyNames[] = 'dynamic_blocks';
			$propertyNames[] = 'dynamic_blocks_locales';
		}
		$propertyNames = array_values(array_unique($propertyNames));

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

		foreach ($rows as $row) {
			$objectId = (int) $row['object_id'];
			if (!isset($byId[$objectId])) {
				continue;
			}
			$name = (string) ($row['name'] ?? '');
			$rawValue = $row['value'];
			$decoded = is_string($rawValue) ? json_decode($rawValue, true) : $rawValue;
			if ('title' === $name) {
				$byId[$objectId]['title'] = $decoded;
			} elseif ('settings' === $name && is_array($decoded)) {
				$byId[$objectId]['settings'] = $decoded;
			} elseif ('dynamic_blocks' === $name) {
				$byId[$objectId]['blocks'] = $decoded;
			} elseif ('dynamic_blocks_locales' === $name) {
				$byId[$objectId]['localizedBlocks'] = $decoded;
			} elseif (isset($allowedSet[$name])) {
				$byId[$objectId]['properties'][$name] = $decoded;
			}
		}

		return array_values($byId);
	}
}
