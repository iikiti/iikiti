<?php

declare(strict_types=1);

namespace iikiti\Extension\DamEnrichment\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use iikiti\Extension\DamEnrichment\Entity\DamEnrichmentProposal;

/**
 * @extends ServiceEntityRepository<DamEnrichmentProposal>
 */
class DamEnrichmentProposalRepository extends ServiceEntityRepository
{
	public function __construct(ManagerRegistry $registry)
	{
		parent::__construct($registry, DamEnrichmentProposal::class);
	}

	/**
	 * @return list<DamEnrichmentProposal>
	 */
	public function findPendingByAsset(int|string $assetId): array
	{
		return $this->createQueryBuilder('p')->
			andWhere('p.assetId = :assetId')->
			andWhere('p.status = :status')->
			setParameter('assetId', (string) $assetId)->
			setParameter('status', DamEnrichmentProposal::STATUS_PENDING)->
			orderBy('p.createdAt', \SortDirection::Descending)->
			getQuery()->
			getResult();
	}

	public function findActivePendingByAsset(int|string $assetId): ?DamEnrichmentProposal
	{
		return $this->createQueryBuilder('p')->
			andWhere('p.assetId = :assetId')->
			andWhere('p.status = :status')->
			andWhere('p.workflowInstanceId IS NOT NULL')->
			setParameter('assetId', (string) $assetId)->
			setParameter('status', DamEnrichmentProposal::STATUS_PENDING)->
			orderBy('p.createdAt', \SortDirection::Descending)->
			setMaxResults(1)->
			getQuery()->
			getOneOrNullResult();
	}

	public function findByWorkflowInstanceId(int|string $workflowInstanceId): ?DamEnrichmentProposal
	{
		return $this->findOneBy(['workflowInstanceId' => (string) $workflowInstanceId]);
	}

	/**
	 * @return array{items: list<DamEnrichmentProposal>, total: int}
	 */
	public function findPaginated(?string $status = null, int|string|null $assetId = null, int $page = 1, int $itemsPerPage = 25): array
	{
		$page = max(1, $page);
		$itemsPerPage = max(1, min(100, $itemsPerPage));

		$qb = $this->createQueryBuilder('p');
		if (null !== $status && '' !== $status) {
			$qb->andWhere('p.status = :status')->setParameter('status', $status);
		}
		if (null !== $assetId && '' !== (string) $assetId) {
			$qb->andWhere('p.assetId = :assetId')->setParameter('assetId', (string) $assetId);
		}

		$countQb = clone $qb;
		$total = (int) $countQb->select('COUNT(p.id)')->getQuery()->getSingleScalarResult();

		$items = $qb->orderBy('p.createdAt', \SortDirection::Descending)->
			setFirstResult(($page - 1) * $itemsPerPage)->
			setMaxResults($itemsPerPage)->
			getQuery()->
			getResult();

		return [
			'items' => $items,
			'total' => $total,
		];
	}

	public function countPending(): int
	{
		return (int) $this->createQueryBuilder('p')->
			select('COUNT(p.id)')->
			andWhere('p.status = :status')->
			andWhere('p.workflowInstanceId IS NOT NULL')->
			setParameter('status', DamEnrichmentProposal::STATUS_PENDING)->
			getQuery()->
			getSingleScalarResult();
	}
}
