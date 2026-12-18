<?php

declare(strict_types=1);

namespace iikiti\CMS\Repository\Object;

use Doctrine\Persistence\ManagerRegistry;
use iikiti\CMS\Entity\Object\ReusableBlock;
use iikiti\CMS\Entity\ObjectProperty;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\ObjectRepository;
use iikiti\CMS\Service\DatabaseCacheManager;

/**
 * Repository for {@see ReusableBlock} entities (synced components and starter patterns).
 *
 * @template-extends ObjectRepository<ReusableBlock>
 */
class ReusableBlockRepository extends ObjectRepository
{
	public function __construct(
		ManagerRegistry $registry,
		SiteRegistry $siteRegistry,
		DatabaseCacheManager $cacheManager,
		string $entityClass = ReusableBlock::class,
	) {
		parent::__construct($registry, $siteRegistry, $cacheManager, $entityClass);
	}

	/**
	 * Loads reusable blocks available to the given site (the site's own blocks
	 * plus global `site_id = 0` shared blocks), with properties eager-loaded.
	 *
	 * @return list<ReusableBlock>
	 */
	public function findAvailableForSite(
		int $siteId,
		?string $kind = null,
		?string $category = null,
		?string $search = null,
	): array {
		$qb = $this->createQueryBuilder('o', null, ['filterBySite' => false])->
			leftJoin('o.properties', 'all_props')->
			addSelect('all_props')->
			andWhere('o.site IN (:siteIds)')->
			setParameter('siteIds', $siteId > 0 ? [0, $siteId] : [0]);

		if (null !== $kind && '' !== trim($kind)) {
			$qb->andWhere('o.kind = :kind')->setParameter('kind', strtolower(trim($kind)));
		}
		if (null !== $category && '' !== trim($category)) {
			$qb->andWhere('o.category = :category')->setParameter('category', trim($category));
		}

		$qb->orderBy('o.id', \SortDirection::Descending);

		/** @var list<ReusableBlock> $items */
		$items = $this->_executeAndCache($qb, [
			'operation' => 'findAvailableForSite',
			'site_id' => $siteId,
			'kind' => $kind,
			'category' => $category,
			'dependentClasses' => [ObjectProperty::class],
		]);

		if (null === $search || '' === trim($search)) {
			return $items;
		}

		$needle = mb_strtolower(trim($search));

		return array_values(array_filter($items, static function (ReusableBlock $block) use ($needle): bool {
			$title = mb_strtolower($block->getTitle());
			$cat = mb_strtolower((string) $block->getCategory());
			$slug = mb_strtolower((string) $block->getSlug());

			return str_contains($title, $needle) || str_contains($cat, $needle) || str_contains($slug, $needle);
		}));
	}

	/**
	 * Batch-loads reusable blocks by IDs accessible to `$siteId`, indexed by string ID.
	 *
	 * @param list<int> $ids
	 *
	 * @return array<int, ReusableBlock>
	 */
	public function findByIdsForSite(array $ids, int $siteId): array
	{
		$ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)));
		if ([] === $ids) {
			return [];
		}

		$qb = $this->createQueryBuilder('o', null, ['filterBySite' => false])->
			leftJoin('o.properties', 'all_props')->
			addSelect('all_props')->
			andWhere('o.id IN (:ids)')->
			andWhere('o.site IN (:siteIds)')->
			setParameter('ids', $ids)->
			setParameter('siteIds', $siteId > 0 ? [0, $siteId] : [0]);

		/** @var list<ReusableBlock> $rows */
		$rows = $this->_executeAndCache($qb, [
			'operation' => 'findByIdsForSite',
			'ids' => $ids,
			'site_id' => $siteId,
			'dependentClasses' => [ObjectProperty::class],
		]);

		$byId = [];
		foreach ($rows as $row) {
			$id = $row->getId();
			if (null !== $id) {
				$byId[(int) $id] = $row;
			}
		}

		return $byId;
	}
}
