<?php

declare(strict_types=1);

namespace iikiti\Extension\Directory\Service;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Content\Publishing\PublishedContentContext;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\ObjectProperty;
use iikiti\CMS\Profiler\ProfilerTimer;
use iikiti\CMS\Service\DatabaseCacheManager;
use iikiti\Extension\Directory\Entity\DirectoryDefinition;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * Edge-cache-safe faceted directory query service backed by `directory_entry_index`.
 * Enforces strict allowlists, regex-guarded numeric range casts, multi-select exact
 * filters, custom sort options, accurate totals past last page, and generation-keyed caching.
 */
final readonly class DirectoryQueryService
{
	private const MAX_FILTER_KEYS = 20;
	private const MAX_FILTER_VALUES = 50;
	private const MAX_FILTER_VALUE_LEN = 128;

	public function __construct(
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
		private CacheInterface $databaseCache,
		private DatabaseCacheManager $cacheManager,
		private PublishedContentContext $publishedContext,
		private ?ProfilerTimer $profilerTimer = null,
	) {
	}

	/**
	 * @param array<string,mixed> $rawParams
	 *
	 * @return array{
	 *     items:list<array<string,mixed>>,
	 *     total:int,
	 *     page:int,
	 *     limit:int,
	 *     totalPages:int,
	 *     facets:array<string,list<array{value:string,label:string,count:int}>>,
	 *     bounds:?array{minLat:float,minLng:float,maxLat:float,maxLng:float}
	 * }
	 */
	public function query(DirectoryDefinition $directory, array $rawParams, bool $bypassSharedCache = false): array
	{
		$run = function () use ($directory, $rawParams, $bypassSharedCache): array {
			$normalized = $this->normalizeParams($directory, $rawParams);
			if ($bypassSharedCache) {
				return $this->executeSql($directory, $normalized);
			}

			$siteId = $directory->getSiteId();
			$dirGen = $this->cacheManager->getGeneration(DirectoryDefinition::class);
			$dbGen = $this->cacheManager->getGeneration(DbObject::class);
			$propGen = $this->cacheManager->getGeneration(ObjectProperty::class);
			$pubDisc = $this->publishedContext->cacheDiscriminator();
			$cacheKey = sprintf(
				'dir_q_%d_%s_d%d_g%d_p%d_%s_%s',
				$siteId,
				$directory->getSlug(),
				$dirGen,
				$dbGen,
				$propGen,
				$pubDisc,
				hash('sha256', json_encode($normalized, \JSON_THROW_ON_ERROR)),
			);

			/** @var array{items:list<array<string,mixed>>,total:int,page:int,limit:int,totalPages:int,facets:array<string,list<array{value:string,label:string,count:int}>>,bounds:?array{minLat:float,minLng:float,maxLat:float,maxLng:float}} */
			return $this->databaseCache->get($cacheKey, function (ItemInterface $item) use ($directory, $normalized): array {
				$item->expiresAfter(120);

				return $this->executeSql($directory, $normalized);
			});
		};

		if (null !== $this->profilerTimer) {
			return $this->profilerTimer->measure('iikiti.directory.query', $run, 'directory');
		}

		return $run();
	}

	/**
	 * @param array<string,mixed> $rawParams
	 *
	 * @return array{q:string,filters:array<string,mixed>,bbox:?array{0:float,1:float,2:float,3:float},sort:string,page:int,limit:int}
	 */
	public function normalizeParams(DirectoryDefinition $directory, array $rawParams): array
	{
		$q = is_string($rawParams['q'] ?? null) ? mb_substr(trim($rawParams['q']), 0, 128) : '';

		$allowedFacets = is_array($directory->getFacetsConfig()['fields'] ?? null) ? $directory->getFacetsConfig()['fields'] : [];
		$rawFilters = is_array($rawParams['f'] ?? null) ? $rawParams['f'] : [];
		$filters = [];
		foreach ($rawFilters as $key => $value) {
			if (count($filters) >= self::MAX_FILTER_KEYS) {
				break;
			}
			if (!is_string($key) || !array_key_exists($key, $allowedFacets)) {
				continue;
			}
			if (is_array($value)) {
				if (isset($value['min']) || isset($value['max'])) {
					$range = [];
					if (is_numeric($value['min'] ?? null)) {
						$range['min'] = (float) $value['min'];
					}
					if (is_numeric($value['max'] ?? null)) {
						$range['max'] = (float) $value['max'];
					}
					if ([] !== $range) {
						$filters[$key] = $range;
					}
				} else {
					$bounded = [];
					foreach ($value as $item) {
						if (is_scalar($item)) {
							$bounded[] = mb_substr(trim((string) $item), 0, self::MAX_FILTER_VALUE_LEN);
						}
						if (count($bounded) >= self::MAX_FILTER_VALUES) {
							break;
						}
					}
					if ([] !== $bounded) {
						$filters[$key] = $bounded;
					}
				}
			} elseif (is_scalar($value)) {
				$filters[$key] = mb_substr(trim((string) $value), 0, self::MAX_FILTER_VALUE_LEN);
			}
		}

		$bbox = null;
		if (is_string($rawParams['bbox'] ?? null)) {
			$parts = array_map('trim', explode(',', $rawParams['bbox']));
			if (4 === count($parts) && is_numeric($parts[0]) && is_numeric($parts[1]) && is_numeric($parts[2]) && is_numeric($parts[3])) {
				$minLng = (float) $parts[0];
				$minLat = (float) $parts[1];
				$maxLng = (float) $parts[2];
				$maxLat = (float) $parts[3];
				if ($minLng >= -180.0 && $maxLng <= 180.0 && $minLat >= -90.0 && $maxLat <= 90.0 && $minLng <= $maxLng && $minLat <= $maxLat) {
					$bbox = [$minLng, $minLat, $maxLng, $maxLat];
				}
			}
		}

		$sortConfig = $directory->getSortConfig();
		$defaultSort = is_string($sortConfig['default'] ?? null) ? $sortConfig['default'] : 'newest';
		$allowedSorts = is_array($sortConfig['options'] ?? null) ? $sortConfig['options'] : [];
		$requestedSort = is_string($rawParams['sort'] ?? null) ? trim($rawParams['sort']) : $defaultSort;
		$sort = ('newest' === $requestedSort || 'title_asc' === $requestedSort || 'title_desc' === $requestedSort || array_key_exists($requestedSort, $allowedSorts)) ?
			$requestedSort :
			$defaultSort;

		$defaultLimit = is_numeric($directory->getDisplayConfig()['pageSize'] ?? null) ? (int) $directory->getDisplayConfig()['pageSize'] : 20;
		$limit = is_numeric($rawParams['limit'] ?? null) ? (int) $rawParams['limit'] : $defaultLimit;
		$limit = max(1, min(100, $limit));

		$page = is_numeric($rawParams['page'] ?? null) ? (int) $rawParams['page'] : 1;
		$page = max(1, min(500, $page));

		return [
			'q' => $q,
			'filters' => $filters,
			'bbox' => $bbox,
			'sort' => $sort,
			'page' => $page,
			'limit' => $limit,
		];
	}

	/**
	 * @param array{q:string,filters:array<string,mixed>,bbox:?array{0:float,1:float,2:float,3:float},sort:string,page:int,limit:int} $params
	 *
	 * @return array{
	 *     items:list<array<string,mixed>>,
	 *     total:int,
	 *     page:int,
	 *     limit:int,
	 *     totalPages:int,
	 *     facets:array<string,list<array{value:string,label:string,count:int}>>,
	 *     bounds:?array{minLat:float,minLng:float,maxLat:float,maxLng:float}
	 * }
	 */
	private function executeSql(DirectoryDefinition $directory, array $params): array
	{
		$table = $this->tableNames->resolve('directory_entry_index');
		$where = [
			'site_id = :siteId',
			'content_type_slug = :ctSlug',
			'is_published = TRUE',
		];
		$bind = [
			'siteId' => $directory->getSiteId(),
			'ctSlug' => $directory->getContentTypeSlug(),
		];

		if ('' !== $params['q']) {
			$where[] = "search_vector @@ websearch_to_tsquery('english', :q)";
			$bind['q'] = $params['q'];
		}

		if (null !== $params['bbox']) {
			$where[] = 'latitude BETWEEN :minLat AND :maxLat AND longitude BETWEEN :minLng AND :maxLng';
			$bind['minLng'] = $params['bbox'][0];
			$bind['minLat'] = $params['bbox'][1];
			$bind['maxLng'] = $params['bbox'][2];
			$bind['maxLat'] = $params['bbox'][3];
		}

		$allowedFacets = is_array($directory->getFacetsConfig()['fields'] ?? null) ? $directory->getFacetsConfig()['fields'] : [];
		$idx = 0;
		foreach ($params['filters'] as $key => $val) {
			$cfg = is_array($allowedFacets[$key] ?? null) ? $allowedFacets[$key] : [];
			$kind = is_string($cfg['kind'] ?? null) ? $cfg['kind'] : 'exact';
			if ('taxonomy' === $kind) {
				$ids = is_array($val) ? array_values(array_filter(array_map('intval', $val), static fn (int $i): bool => $i > 0)) : ((int) $val > 0 ? [(int) $val] : []);
				if ([] !== $ids) {
					$paramName = 'termIds_'.$idx++;
					$where[] = sprintf('term_ids && CAST(:%s AS bigint[])', $paramName);
					$bind[$paramName] = '{'.implode(',', array_slice($ids, 0, self::MAX_FILTER_VALUES)).'}';
				}
			} elseif ('range' === $kind && is_array($val)) {
				if (is_numeric($val['min'] ?? null)) {
					$kParam = 'fk_'.$idx;
					$vParam = 'fv_'.$idx++;
					$where[] = sprintf("(CASE WHEN (facet_values->>:%s) ~ '^-?[0-9]+(\\.[0-9]+)?$' THEN (facet_values->>:%s)::double precision ELSE NULL END) >= :%s", $kParam, $kParam, $vParam);
					$bind[$kParam] = $key;
					$bind[$vParam] = (float) $val['min'];
				}
				if (is_numeric($val['max'] ?? null)) {
					$kParam = 'fk_'.$idx;
					$vParam = 'fv_'.$idx++;
					$where[] = sprintf("(CASE WHEN (facet_values->>:%s) ~ '^-?[0-9]+(\\.[0-9]+)?$' THEN (facet_values->>:%s)::double precision ELSE NULL END) <= :%s", $kParam, $kParam, $vParam);
					$bind[$kParam] = $key;
					$bind[$vParam] = (float) $val['max'];
				}
			} elseif (is_array($val) && [] !== $val) {
				$kParam = 'fk_'.$idx;
				$vParam = 'fv_'.$idx++;
				$escaped = array_map(static fn (mixed $v): string => '"'.str_replace(['\\', '"'], ['\\\\', '\\"'], (string) $v).'"', $val);
				$where[] = sprintf('(facet_values->>:%s) = ANY(CAST(:%s AS text[]))', $kParam, $vParam);
				$bind[$kParam] = $key;
				$bind[$vParam] = '{'.implode(',', $escaped).'}';
			} elseif (is_scalar($val) && '' !== (string) $val) {
				$kParam = 'fk_'.$idx;
				$vParam = 'fv_'.$idx++;
				$where[] = sprintf('facet_values->>:%s = :%s', $kParam, $vParam);
				$bind[$kParam] = $key;
				$bind[$vParam] = (string) $val;
			}
		}

		$whereSql = implode(' AND ', $where);
		$orderBind = $bind;
		if ('title_asc' === $params['sort']) {
			$orderSql = 'title ASC, entry_id ASC';
		} elseif ('title_desc' === $params['sort']) {
			$orderSql = 'title DESC, entry_id DESC';
		} elseif ('newest' === $params['sort']) {
			$orderSql = 'updated_at DESC, entry_id DESC';
		} else {
			$sortOptions = is_array($directory->getSortConfig()['options'] ?? null) ? $directory->getSortConfig()['options'] : [];
			$opt = $sortOptions[$params['sort']] ?? null;
			$dir = is_array($opt) && 'desc' === strtolower((string) ($opt['dir'] ?? 'asc')) ? 'DESC' : 'ASC';
			$field = is_array($opt) && is_string($opt['field'] ?? null) ? trim($opt['field']) : $params['sort'];
			if (1 === preg_match('/^[a-zA-Z0-9_]{1,64}$/', $field)) {
				$orderSql = sprintf('sort_values->>:sortField %s NULLS LAST, entry_id ASC', $dir);
				$orderBind['sortField'] = $field;
			} else {
				$orderSql = 'updated_at DESC, entry_id DESC';
			}
		}

		$offset = ($params['page'] - 1) * $params['limit'];

		// Query 1: Paginated items
		$rows = $this->connection->fetchAllAssociative(
			sprintf(
				'SELECT entry_id, title, slug, path, latitude, longitude, facet_values, term_ids, updated_at
				 FROM %s
				 WHERE %s
				 ORDER BY %s
				 LIMIT %d OFFSET %d',
				$table,
				$whereSql,
				$orderSql,
				$params['limit'],
				$offset,
			),
			$orderBind,
		);

		$items = [];
		foreach ($rows as $row) {
			$items[] = [
				'id' => (int) $row['entry_id'],
				'title' => (string) $row['title'],
				'slug' => (string) $row['slug'],
				'path' => null !== $row['path'] ? (string) $row['path'] : null,
				'latitude' => null !== $row['latitude'] ? (float) $row['latitude'] : null,
				'longitude' => null !== $row['longitude'] ? (float) $row['longitude'] : null,
				'fields' => is_string($row['facet_values']) ? (json_decode($row['facet_values'], true) ?? []) : (is_array($row['facet_values']) ? $row['facet_values'] : []),
				'updatedAt' => (string) $row['updated_at'],
			];
		}

		// Query 2: Accurate total count (even past last page) + geo bounds
		$statsRow = $this->connection->fetchAssociative(
			sprintf(
				'SELECT COUNT(*) AS total_count,
				        MIN(latitude) AS min_lat, MAX(latitude) AS max_lat,
				        MIN(longitude) AS min_lng, MAX(longitude) AS max_lng
				 FROM %s
				 WHERE %s',
				$table,
				$whereSql,
			),
			$bind,
		);

		$total = is_array($statsRow) ? (int) ($statsRow['total_count'] ?? 0) : 0;
		$bounds = null;
		if (is_array($statsRow) && null !== $statsRow['min_lat'] && null !== $statsRow['min_lng'] && null !== $statsRow['max_lat'] && null !== $statsRow['max_lng']) {
			$bounds = [
				'minLat' => (float) $statsRow['min_lat'],
				'minLng' => (float) $statsRow['min_lng'],
				'maxLat' => (float) $statsRow['max_lat'],
				'maxLng' => (float) $statsRow['max_lng'],
			];
		}

		// Facet counts for configured exact/taxonomy facets
		$facets = [];
		foreach ($allowedFacets as $facetKey => $cfg) {
			if (!is_string($facetKey) || !is_array($cfg)) {
				continue;
			}
			$kind = is_string($cfg['kind'] ?? null) ? $cfg['kind'] : 'exact';
			if ('exact' === $kind) {
				$fRows = $this->connection->fetchAllAssociative(
					sprintf(
						"SELECT facet_values->>:facetKey AS val, COUNT(*) AS cnt
						 FROM %s
						 WHERE %s AND jsonb_exists(facet_values, :facetKey) AND facet_values->>:facetKey <> ''
						 GROUP BY val
						 ORDER BY cnt DESC, val ASC
						 LIMIT 50",
						$table,
						$whereSql,
					),
					[...$bind, 'facetKey' => $facetKey],
				);
				$buckets = [];
				foreach ($fRows as $fr) {
					$v = (string) ($fr['val'] ?? '');
					if ('' !== $v) {
						$buckets[] = ['value' => $v, 'label' => $v, 'count' => (int) ($fr['cnt'] ?? 0)];
					}
				}
				$facets[$facetKey] = $buckets;
			} elseif ('taxonomy' === $kind) {
				$fRows = $this->connection->fetchAllAssociative(
					sprintf(
						'SELECT t.term_id AS val, COUNT(*) AS cnt
						 FROM %s, unnest(COALESCE(term_ids, ARRAY[]::bigint[])) AS t(term_id)
						 WHERE %s
						 GROUP BY t.term_id
						 ORDER BY cnt DESC, t.term_id ASC
						 LIMIT 50',
						$table,
						$whereSql,
					),
					$bind,
				);
				$buckets = [];
				foreach ($fRows as $fr) {
					$v = (string) ($fr['val'] ?? '');
					if ('' !== $v) {
						$buckets[] = ['value' => $v, 'label' => 'Term #'.$v, 'count' => (int) ($fr['cnt'] ?? 0)];
					}
				}
				$facets[$facetKey] = $buckets;
			}
		}

		return [
			'items' => $items,
			'total' => $total,
			'page' => $params['page'],
			'limit' => $params['limit'],
			'totalPages' => max(1, (int) ceil($total / $params['limit'])),
			'facets' => $facets,
			'bounds' => $bounds,
		];
	}
}
