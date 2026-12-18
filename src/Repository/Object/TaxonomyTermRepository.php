<?php

declare(strict_types=1);

namespace iikiti\CMS\Repository\Object;

use Doctrine\Persistence\ManagerRegistry;
use iikiti\CMS\Entity\Object\TaxonomyTerm;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\ObjectRepository;
use iikiti\CMS\Service\DatabaseCacheManager;

/**
 * @template-extends ObjectRepository<TaxonomyTerm>
 */
class TaxonomyTermRepository extends ObjectRepository
{
	public function __construct(
		ManagerRegistry $registry,
		SiteRegistry $siteRegistry,
		DatabaseCacheManager $cacheManager,
		string $entityClass = TaxonomyTerm::class,
	) {
		parent::__construct($registry, $siteRegistry, $cacheManager, $entityClass);
	}

	/**
	 * @return list<TaxonomyTerm>
	 */
	public function findByTaxonomy(int $taxonomyId, ?int $siteId = null): array
	{
		$qb = $this->createQueryBuilder('tt', null, ['filterBySite' => false, 'filterByPublished' => false])->
			leftJoin('tt.properties', 'props')->
			addSelect('props')->
			where('tt.taxonomyId = :taxId')->
			setParameter('taxId', $taxonomyId);

		if (null !== $siteId) {
			$qb->andWhere('tt.site = :siteId OR tt.site = :globalSiteId')->
				setParameter('siteId', $siteId)->
				setParameter('globalSiteId', 0);
		}

		/** @var list<TaxonomyTerm> */
		return $qb->orderBy('tt.position', \SortDirection::Ascending)->
			addOrderBy('tt.id', \SortDirection::Ascending)->
			getQuery()->
			getResult();
	}
}
