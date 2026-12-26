<?php

declare(strict_types=1);

namespace iikiti\CMS\Search\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use iikiti\CMS\Search\Entity\SearchMerchandisingRule;

/**
 * @extends ServiceEntityRepository<SearchMerchandisingRule>
 */
class SearchMerchandisingRuleRepository extends ServiceEntityRepository
{
	public function __construct(
		ManagerRegistry $registry,
		string $entityClass = SearchMerchandisingRule::class,
	) {
		parent::__construct($registry, $entityClass);
	}

	/**
	 * Fetch all enabled merchandising rules (with eagerly joined targets) for the
	 * given site and index slug, ordered by priority ascending then ID ascending.
	 *
	 * @return list<SearchMerchandisingRule>
	 */
	public function findEnabledForSiteAndIndex(int $siteId, string $indexSlug): array
	{
		$normalizedSlug = strtolower(trim($indexSlug));

		$qb = $this->createQueryBuilder('r')
			->leftJoin('r.targets', 't')
			->addSelect('t')
			->where('r.enabled = true')
			->andWhere('r.siteId = :siteId')
			->andWhere('(r.indexSlug IS NULL OR LOWER(r.indexSlug) = :indexSlug)')
			->setParameter('siteId', $siteId)
			->setParameter('indexSlug', $normalizedSlug)
			->orderBy('r.priority', 'ASC')
			->addOrderBy('r.id', 'ASC');

		/** @var list<SearchMerchandisingRule> $result */
		$result = $qb->getQuery()->getResult();

		return $result;
	}
}
