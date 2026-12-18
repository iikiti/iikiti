<?php

declare(strict_types=1);

namespace iikiti\Extension\ConsentManagement\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use iikiti\Extension\ConsentManagement\Entity\ConsentReceipt;

/**
 * @extends ServiceEntityRepository<ConsentReceipt>
 */
class ConsentReceiptRepository extends ServiceEntityRepository
{
	public function __construct(ManagerRegistry $registry)
	{
		parent::__construct($registry, ConsentReceipt::class);
	}

	public function findByProofToken(string $proofToken): ?ConsentReceipt
	{
		return $this->findOneBy(['proofToken' => $proofToken]);
	}

	/**
	 * @return list<ConsentReceipt>
	 */
	public function findForSite(int $siteId, int $page = 1, int $itemsPerPage = 25, ?string $search = null, ?string $framework = null): array
	{
		$qb = $this->createQueryBuilder('r')->
			andWhere('r.siteId = :siteId')->
			setParameter('siteId', $siteId)->
			orderBy('r.createdAt', \SortDirection::Descending)->
			setFirstResult(max(0, ($page - 1) * $itemsPerPage))->
			setMaxResults(max(1, min(200, $itemsPerPage)));

		if (null !== $framework && '' !== $framework) {
			$qb->andWhere('r.legalFramework = :framework')->setParameter('framework', $framework);
		}
		if (null !== $search && '' !== trim($search)) {
			$qb->andWhere('r.proofToken LIKE :q OR r.subjectId LIKE :q')->
				setParameter('q', '%'.trim($search).'%');
		}

		/** @var list<ConsentReceipt> $rows */
		$rows = $qb->getQuery()->getResult();

		return $rows;
	}

	public function countForSite(int $siteId): int
	{
		return (int) $this->createQueryBuilder('r')->
			select('COUNT(r.id)')->
			andWhere('r.siteId = :siteId')->
			setParameter('siteId', $siteId)->
			getQuery()->
			getSingleScalarResult();
	}

	public function pruneOlderThan(\DateTimeImmutable $cutoff): int
	{
		return $this->createQueryBuilder('r')->
			delete()->
			andWhere('r.createdAt < :cutoff')->
			setParameter('cutoff', $cutoff)->
			getQuery()->
			execute();
	}
}
