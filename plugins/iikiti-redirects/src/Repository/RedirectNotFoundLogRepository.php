<?php

declare(strict_types=1);

namespace iikiti\Extension\Redirects\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use iikiti\Extension\Redirects\Entity\RedirectNotFoundLog;

/**
 * @extends ServiceEntityRepository<RedirectNotFoundLog>
 */
class RedirectNotFoundLogRepository extends ServiceEntityRepository
{
	public function __construct(ManagerRegistry $registry)
	{
		parent::__construct($registry, RedirectNotFoundLog::class);
	}

	/**
	 * @param array{
	 *     status?: ?string,
	 *     sort?: string,
	 *     search?: ?string,
	 *     page?: int,
	 *     limit?: int
	 * } $filters
	 *
	 * @return array{items: list<RedirectNotFoundLog>, total: int, page: int, limit: int}
	 */
	public function searchForSite(int $siteId, array $filters = []): array
	{
		$page = max(1, $filters['page'] ?? 1);
		$limit = min(200, max(1, $filters['limit'] ?? 50));

		$qb = $this->createQueryBuilder('l')->
			andWhere('l.siteId = :siteId')->
			setParameter('siteId', $siteId);

		if (isset($filters['status']) && '' !== $filters['status'] && 'all' !== $filters['status']) {
			$qb->andWhere('l.status = :status')->setParameter('status', $filters['status']);
		}
		if (isset($filters['search']) && '' !== trim($filters['search'])) {
			$term = '%'.strtolower(trim($filters['search'])).'%';
			$qb->andWhere('LOWER(l.path) LIKE :search OR LOWER(COALESCE(l.lastReferrer, \'\')) LIKE :search')->
				setParameter('search', $term);
		}

		$countQb = clone $qb;
		$total = (int) $countQb->select('COUNT(l.id)')->getQuery()->getSingleScalarResult();

		match ($filters['sort'] ?? 'hits') {
			'lastSeen' => $qb->orderBy('l.lastSeenAt', \SortDirection::Descending)->addOrderBy('l.hitCount', \SortDirection::Descending),
			'firstSeen' => $qb->orderBy('l.firstSeenAt', \SortDirection::Descending)->addOrderBy('l.hitCount', \SortDirection::Descending),
			default => $qb->orderBy('l.hitCount', \SortDirection::Descending)->addOrderBy('l.lastSeenAt', \SortDirection::Descending),
		};

		/** @var list<RedirectNotFoundLog> $items */
		$items = $qb->
			setFirstResult(($page - 1) * $limit)->
			setMaxResults($limit)->
			getQuery()->
			getResult();

		return [
			'items' => $items,
			'total' => $total,
			'page' => $page,
			'limit' => $limit,
		];
	}
}
