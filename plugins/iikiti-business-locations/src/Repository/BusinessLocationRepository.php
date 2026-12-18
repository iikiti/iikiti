<?php

declare(strict_types=1);

namespace iikiti\Extension\BusinessLocations\Repository;

use Doctrine\Persistence\ManagerRegistry;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\ObjectRepository;
use iikiti\CMS\Service\DatabaseCacheManager;
use iikiti\Extension\BusinessLocations\Entity\BusinessLocation;

/**
 * @extends ObjectRepository<BusinessLocation>
 */
class BusinessLocationRepository extends ObjectRepository
{
	public function __construct(ManagerRegistry $registry, SiteRegistry $siteRegistry, DatabaseCacheManager $cacheManager)
	{
		parent::__construct($registry, $siteRegistry, $cacheManager, BusinessLocation::class);
	}

	/**
	 * @return list<BusinessLocation>
	 */
	public function findForSite(int $siteId): array
	{
		/** @var list<BusinessLocation> $results */
		$results = $this->createQueryBuilder('o', null, ['filterBySite' => false])->
			leftJoin('o.properties', 'p')->
			addSelect('p')->
			andWhere('o.site = :siteId')->
			setParameter('siteId', $siteId)->
			orderBy('o.id', \SortDirection::Ascending)->
			getQuery()->
			getResult();

		return $results;
	}

	public function findPrimaryForSite(int $siteId): ?BusinessLocation
	{
		$locations = $this->findForSite($siteId);
		foreach ($locations as $location) {
			if ($location->isPrimary()) {
				return $location;
			}
		}

		return $locations[0] ?? null;
	}

	public function findBySlugForSite(int $siteId, string $slug): ?BusinessLocation
	{
		$normalized = strtolower(trim($slug));
		foreach ($this->findForSite($siteId) as $location) {
			if (strtolower($location->getSlug()) === $normalized) {
				return $location;
			}
		}

		return null;
	}
}
