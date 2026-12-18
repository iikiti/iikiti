<?php

declare(strict_types=1);

namespace iikiti\Extension\BusinessLocations\Repository;

use Doctrine\Persistence\ManagerRegistry;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\ObjectRepository;
use iikiti\CMS\Service\DatabaseCacheManager;
use iikiti\Extension\BusinessLocations\Entity\Business;

/**
 * @extends ObjectRepository<Business>
 */
class BusinessRepository extends ObjectRepository
{
	public function __construct(ManagerRegistry $registry, SiteRegistry $siteRegistry, DatabaseCacheManager $cacheManager)
	{
		parent::__construct($registry, $siteRegistry, $cacheManager, Business::class);
	}

	/**
	 * @return list<Business>
	 */
	public function findForSite(int $siteId): array
	{
		/** @var list<Business> $results */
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

	public function findPrimaryForSite(int $siteId): ?Business
	{
		$businesses = $this->findForSite($siteId);
		foreach ($businesses as $business) {
			if ($business->isPrimary()) {
				return $business;
			}
		}

		return $businesses[0] ?? null;
	}

	public function findBySlugForSite(int $siteId, string $slug): ?Business
	{
		$normalized = strtolower(trim($slug));
		foreach ($this->findForSite($siteId) as $business) {
			if (strtolower($business->getSlug()) === $normalized) {
				return $business;
			}
		}

		return null;
	}
}
