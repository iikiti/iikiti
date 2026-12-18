<?php

declare(strict_types=1);

namespace iikiti\Extension\Importers\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use iikiti\Extension\Importers\Entity\ImportRun;

/**
 * @extends ServiceEntityRepository<ImportRun>
 */
final class ImportRunRepository extends ServiceEntityRepository
{
	public function __construct(ManagerRegistry $registry)
	{
		parent::__construct($registry, ImportRun::class);
	}

	public function findForSite(int $siteId, int $runId): ?ImportRun
	{
		$run = $this->find($runId);
		if (!$run instanceof ImportRun || $run->getSiteId() !== $siteId) {
			return null;
		}

		return $run;
	}

	public function findByBatchJobId(int $batchJobId): ?ImportRun
	{
		$run = $this->findOneBy(['batchJobId' => $batchJobId]);

		return $run instanceof ImportRun ? $run : null;
	}

	/**
	 * @return array{items: list<ImportRun>, total: int, page: int, limit: int}
	 */
	public function paginateForSite(int $siteId, int $page = 1, int $limit = 20): array
	{
		$safePage = max(1, $page);
		$safeLimit = min(100, max(1, $limit));
		$offset = ($safePage - 1) * $safeLimit;

		$qb = $this->createQueryBuilder('r')
			->where('r.siteId = :siteId')
			->setParameter('siteId', $siteId);

		$total = (int) (clone $qb)
			->select('COUNT(r.id)')
			->getQuery()
			->getSingleScalarResult();

		/** @var list<ImportRun> $items */
		$items = $qb
			->orderBy('r.createdAt', 'DESC')
			->addOrderBy('r.id', 'DESC')
			->setFirstResult($offset)
			->setMaxResults($safeLimit)
			->getQuery()
			->getResult();

		return [
			'items' => $items,
			'total' => $total,
			'page' => $safePage,
			'limit' => $safeLimit,
		];
	}

	/**
	 * @return list<ImportRun>
	 */
	public function findExpiredWithStaging(\DateTimeImmutable $cutoff): array
	{
		/** @var list<ImportRun> $rows */
		$rows = $this->createQueryBuilder('r')
			->where('r.stagingDir IS NOT NULL')
			->andWhere('r.expiresAt < :cutoff')
			->andWhere('r.status NOT IN (:active)')
			->setParameter('cutoff', $cutoff)
			->setParameter('active', [ImportRun::STATUS_QUEUED, ImportRun::STATUS_RUNNING])
			->orderBy('r.expiresAt', 'ASC')
			->setMaxResults(200)
			->getQuery()
			->getResult();

		return $rows;
	}
}
