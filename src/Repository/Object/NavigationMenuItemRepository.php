<?php

declare(strict_types=1);

namespace iikiti\CMS\Repository\Object;

use Doctrine\Persistence\ManagerRegistry;
use iikiti\CMS\Entity\Object\NavigationMenuItem;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\ObjectRepository;
use iikiti\CMS\Service\DatabaseCacheManager;

/**
 * @template-extends ObjectRepository<NavigationMenuItem>
 */
class NavigationMenuItemRepository extends ObjectRepository
{
	public function __construct(
		ManagerRegistry $registry,
		SiteRegistry $siteRegistry,
		DatabaseCacheManager $cacheManager,
		string $entityClass = NavigationMenuItem::class,
	) {
		parent::__construct($registry, $siteRegistry, $cacheManager, $entityClass);
	}

	/**
	 * @return list<NavigationMenuItem>
	 */
	public function findByMenu(int $menuId, ?int $siteId = null): array
	{
		$qb = $this->createQueryBuilder('mi', null, ['filterBySite' => false, 'filterByPublished' => false])->
			leftJoin('mi.properties', 'props')->
			addSelect('props')->
			where('mi.menuId = :menuId')->
			setParameter('menuId', $menuId);

		if (null !== $siteId) {
			$qb->andWhere('mi.site = :siteId OR mi.site = :globalSiteId')->
				setParameter('siteId', $siteId)->
				setParameter('globalSiteId', 0);
		}

		/** @var list<NavigationMenuItem> */
		return $qb->orderBy('mi.position', \SortDirection::Ascending)->
			addOrderBy('mi.id', \SortDirection::Ascending)->
			getQuery()->
			getResult();
	}

	/**
	 * @param list<int> $menuIds
	 *
	 * @return array<int,int>
	 */
	public function countByMenuIds(array $menuIds): array
	{
		$cleanIds = array_values(array_unique(array_filter($menuIds, static fn (int $id): bool => $id > 0)));
		if ([] === $cleanIds) {
			return [];
		}

		/** @var list<array{menuId:int|string,cnt:int|string}> $rows */
		$rows = $this->createQueryBuilder('mi', null, ['filterBySite' => false, 'filterByPublished' => false])->
			select('mi.menuId AS menuId, COUNT(mi.id) AS cnt')->
			where('mi.menuId IN (:menuIds)')->
			setParameter('menuIds', $cleanIds)->
			groupBy('mi.menuId')->
			getQuery()->
			getArrayResult();

		$counts = [];
		foreach ($rows as $row) {
			$counts[(int) $row['menuId']] = (int) $row['cnt'];
		}

		return $counts;
	}
}
