<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use iikiti\Extension\Forms\Entity\FormRevision;

/**
 * @extends ServiceEntityRepository<FormRevision>
 */
class FormRevisionRepository extends ServiceEntityRepository
{
	public function __construct(ManagerRegistry $registry)
	{
		parent::__construct($registry, FormRevision::class);
	}

	/**
	 * @return list<FormRevision>
	 */
	public function findForForm(int $siteId, int $formId, ?int $beforeRevision = null, ?string $kind = null, int $limit = 30): array
	{
		$qb = $this->createQueryBuilder('r')->
			andWhere('r.siteId = :siteId')->
			andWhere('r.formId = :formId')->
			setParameter('siteId', $siteId)->
			setParameter('formId', $formId)->
			orderBy('r.revisionNumber', \SortDirection::Descending)->
			setMaxResults(max(1, min(100, $limit)));

		if (null !== $beforeRevision && $beforeRevision > 0) {
			$qb->andWhere('r.revisionNumber < :before')->setParameter('before', $beforeRevision);
		}
		if (null !== $kind && '' !== trim($kind)) {
			$qb->andWhere('r.kind = :kind')->setParameter('kind', trim($kind));
		}

		/** @var list<FormRevision> $rows */
		$rows = $qb->getQuery()->getResult();

		return $rows;
	}

	public function findByFormAndNumber(int $siteId, int $formId, int $revisionNumber): ?FormRevision
	{
		$row = $this->findOneBy([
			'siteId' => $siteId,
			'formId' => $formId,
			'revisionNumber' => $revisionNumber,
		]);

		return $row instanceof FormRevision ? $row : null;
	}

	public function findLatestForForm(int $siteId, int $formId): ?FormRevision
	{
		$rows = $this->findForForm($siteId, $formId, null, null, 1);

		return $rows[0] ?? null;
	}
}
