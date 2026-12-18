<?php

declare(strict_types=1);

namespace iikiti\Extension\ConsentManagement\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use iikiti\Extension\ConsentManagement\Entity\ConsentRecord;

/**
 * @extends ServiceEntityRepository<ConsentRecord>
 */
class ConsentRecordRepository extends ServiceEntityRepository
{
	public function __construct(ManagerRegistry $registry)
	{
		parent::__construct($registry, ConsentRecord::class);
	}

	public function findForUser(int $consentGroupId, int $userId, int $siteId = 0): ?ConsentRecord
	{
		$criteria = [
			'consentGroupId' => $consentGroupId,
			'userId' => $userId,
		];
		if (0 === $consentGroupId && $siteId > 0) {
			$criteria['siteId'] = $siteId;
		}

		return $this->findOneBy($criteria);
	}

	public function findForSubject(int $consentGroupId, string $subjectId, int $siteId = 0): ?ConsentRecord
	{
		$qb = $this->createQueryBuilder('r')->
			andWhere('r.consentGroupId = :groupId')->
			andWhere('r.subjectId = :subjectId')->
			andWhere('r.userId IS NULL')->
			setParameter('groupId', $consentGroupId)->
			setParameter('subjectId', $subjectId)->
			setMaxResults(1);

		if (0 === $consentGroupId && $siteId > 0) {
			$qb->andWhere('r.siteId = :siteId')->setParameter('siteId', $siteId);
		}

		return $qb->getQuery()->getOneOrNullResult();
	}

	/**
	 * @return list<ConsentRecord>
	 */
	public function findForSite(int $siteId, int $page = 1, int $itemsPerPage = 25): array
	{
		/** @var list<ConsentRecord> $rows */
		$rows = $this->createQueryBuilder('r')->
			andWhere('r.siteId = :siteId')->
			setParameter('siteId', $siteId)->
			orderBy('r.updatedAt', \SortDirection::Descending)->
			setFirstResult(max(0, ($page - 1) * $itemsPerPage))->
			setMaxResults(max(1, min(100, $itemsPerPage)))->
			getQuery()->
			getResult();

		return $rows;
	}
}
