<?php

declare(strict_types=1);

namespace iikiti\CMS\Search\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use iikiti\CMS\Search\Entity\SearchSynonym;

/**
 * @extends ServiceEntityRepository<SearchSynonym>
 */
class SearchSynonymRepository extends ServiceEntityRepository
{
	public function __construct(
		ManagerRegistry $registry,
		string $entityClass = SearchSynonym::class,
	) {
		parent::__construct($registry, $entityClass);
	}

	/**
	 * Fetch all enabled synonyms applicable to the given site (including global `site_id = 0`)
	 * and index slug (including wildcard `index_slug IS NULL`).
	 *
	 * @return list<SearchSynonym>
	 */
	public function findEnabledForSiteAndIndex(int $siteId, string $indexSlug): array
	{
		$normalizedSlug = strtolower(trim($indexSlug));

		$qb = $this->createQueryBuilder('s')
			->addSelect('CASE WHEN s.indexSlug IS NULL THEN 0 ELSE 1 END AS HIDDEN idx_specificity')
			->where('s.enabled = true')
			->andWhere('s.siteId IN (:siteIds)')
			->andWhere('(s.indexSlug IS NULL OR LOWER(s.indexSlug) = :indexSlug)')
			->setParameter('siteIds', array_values(array_unique([0, $siteId])))
			->setParameter('indexSlug', $normalizedSlug)
			->orderBy('s.siteId', 'ASC')
			->addOrderBy('idx_specificity', 'ASC')
			->addOrderBy('s.id', 'ASC');

		/** @var list<SearchSynonym> $result */
		$result = $qb->getQuery()->getResult();

		return $result;
	}
}
