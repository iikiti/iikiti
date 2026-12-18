<?php

declare(strict_types=1);

namespace iikiti\CMS\Repository\Object;

use Doctrine\Persistence\ManagerRegistry;
use iikiti\CMS\Entity\Object\NavigationMenu;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\ObjectRepository;
use iikiti\CMS\Service\DatabaseCacheManager;

/**
 * @template-extends ObjectRepository<NavigationMenu>
 */
class NavigationMenuRepository extends ObjectRepository
{
	public function __construct(
		ManagerRegistry $registry,
		SiteRegistry $siteRegistry,
		DatabaseCacheManager $cacheManager,
		string $entityClass = NavigationMenu::class,
	) {
		parent::__construct($registry, $siteRegistry, $cacheManager, $entityClass);
	}

	/**
	 * @return list<NavigationMenu>
	 */
	public function findAvailableForSite(int $siteId): array
	{
		$siteIds = $siteId > 0 ? [$siteId, 0] : [0];

		/** @var list<NavigationMenu> */
		return $this->createQueryBuilder('m', null, ['filterBySite' => false, 'filterByPublished' => false])->
			leftJoin('m.properties', 'props')->
			addSelect('props')->
			where('m.site IN (:siteIds)')->
			setParameter('siteIds', $siteIds)->
			orderBy('m.site', \SortDirection::Descending)->
			addOrderBy('m.id', \SortDirection::Ascending)->
			getQuery()->
			getResult();
	}

	/**
	 * Resolves a menu by slug using site-over-global precedence.
	 */
	public function findBySlugForSite(string $slug, int $siteId): ?NavigationMenu
	{
		$siteIds = $siteId > 0 ? [$siteId, 0] : [0];

		/** @var list<NavigationMenu> $matches */
		$matches = $this->createQueryBuilder('m', null, ['filterBySite' => false, 'filterByPublished' => false])->
			leftJoin('m.properties', 'props')->
			addSelect('props')->
			where('m.slug = :slug')->
			andWhere('m.site IN (:siteIds)')->
			setParameter('slug', $slug)->
			setParameter('siteIds', $siteIds)->
			orderBy('m.site', \SortDirection::Descending)->
			addOrderBy('m.id', \SortDirection::Ascending)->
			getQuery()->
			getResult();

		return $matches[0] ?? null;
	}

	/**
	 * Resolves a menu by assigned location using site-over-global precedence.
	 */
	public function findByLocationForSite(string $location, int $siteId): ?NavigationMenu
	{
		$siteIds = $siteId > 0 ? [$siteId, 0] : [0];

		/** @var list<NavigationMenu> $matches */
		$matches = $this->createQueryBuilder('m', null, ['filterBySite' => false, 'filterByPublished' => false])->
			leftJoin('m.properties', 'props')->
			addSelect('props')->
			where('m.location = :location')->
			andWhere('m.site IN (:siteIds)')->
			setParameter('location', $location)->
			setParameter('siteIds', $siteIds)->
			orderBy('m.site', \SortDirection::Descending)->
			addOrderBy('m.id', \SortDirection::Ascending)->
			getQuery()->
			getResult();

		return $matches[0] ?? null;
	}
}
