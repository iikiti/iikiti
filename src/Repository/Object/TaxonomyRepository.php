<?php

declare(strict_types=1);

namespace iikiti\CMS\Repository\Object;

use Doctrine\Persistence\ManagerRegistry;
use iikiti\CMS\Entity\Object\Taxonomy;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\ObjectRepository;
use iikiti\CMS\Service\DatabaseCacheManager;

/**
 * @template-extends ObjectRepository<Taxonomy>
 */
class TaxonomyRepository extends ObjectRepository
{
	public function __construct(
		ManagerRegistry $registry,
		SiteRegistry $siteRegistry,
		DatabaseCacheManager $cacheManager,
		string $entityClass = Taxonomy::class,
	) {
		parent::__construct($registry, $siteRegistry, $cacheManager, $entityClass);
	}

	/**
	 * @return list<Taxonomy>
	 */
	public function findAvailableForSite(int $siteId): array
	{
		/** @var list<Taxonomy> */
		return $this->createQueryBuilder('t', null, ['filterBySite' => false, 'filterByPublished' => false])->
			leftJoin('t.properties', 'props')->
			addSelect('props')->
			where('t.site IN (:siteIds)')->
			setParameter('siteIds', [$siteId, 0])->
			orderBy('t.id', \SortDirection::Ascending)->
			getQuery()->
			getResult();
	}
}
