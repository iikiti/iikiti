<?php

declare(strict_types=1);

namespace iikiti\CMS\Repository\Object;

use Doctrine\Persistence\ManagerRegistry;
use iikiti\CMS\Entity\Object\ContentRelease;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\ObjectRepository;
use iikiti\CMS\Service\DatabaseCacheManager;

/**
 * @template-extends ObjectRepository<ContentRelease>
 */
class ContentReleaseRepository extends ObjectRepository
{
	public function __construct(
		ManagerRegistry $registry,
		SiteRegistry $siteRegistry,
		DatabaseCacheManager $cacheManager,
		string $entityClass = ContentRelease::class,
	) {
		parent::__construct($registry, $siteRegistry, $cacheManager, $entityClass);
	}

	/**
	 * @return list<ContentRelease>
	 */
	public function findForSite(int $siteId, ?string $status = null, int $limit = 50, int $offset = 0): array
	{
		$qb = $this->createQueryBuilder('r', null, ['filterBySite' => false])->
			where('r.site = :siteId')->
			setParameter('siteId', $siteId)->
			orderBy('r.created_date', \SortDirection::Descending)->
			addOrderBy('r.id', \SortDirection::Descending)->
			setMaxResults(max(1, min(200, $limit)))->
			setFirstResult(max(0, $offset));

		if (null !== $status && '' !== trim($status)) {
			$qb->andWhere('r.releaseStatus = :status')->setParameter('status', trim($status));
		}

		/** @var list<ContentRelease> $results */
		$results = $qb->getQuery()->getResult();

		return $results;
	}

	public function countForSite(int $siteId, ?string $status = null): int
	{
		$qb = $this->createQueryBuilder('r', null, ['filterBySite' => false])->
			select('COUNT(r.id)')->
			where('r.site = :siteId')->
			setParameter('siteId', $siteId);

		if (null !== $status && '' !== trim($status)) {
			$qb->andWhere('r.releaseStatus = :status')->setParameter('status', trim($status));
		}

		return (int) $qb->getQuery()->getSingleScalarResult();
	}

	public function findByIdForSite(int $id, int $siteId): ?ContentRelease
	{
		$release = $this->createQueryBuilder('r', null, ['filterBySite' => false])->
			where('r.id = :id')->
			andWhere('r.site = :siteId')->
			setParameter('id', $id)->
			setParameter('siteId', $siteId)->
			getQuery()->
			getOneOrNullResult();

		return $release instanceof ContentRelease ? $release : null;
	}
}
