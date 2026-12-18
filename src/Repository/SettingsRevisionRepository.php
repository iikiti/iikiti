<?php

declare(strict_types=1);

namespace iikiti\CMS\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use iikiti\CMS\Entity\SettingsRevision;

/**
 * @extends ServiceEntityRepository<SettingsRevision>
 */
class SettingsRevisionRepository extends ServiceEntityRepository
{
	public function __construct(ManagerRegistry $registry)
	{
		parent::__construct($registry, SettingsRevision::class);
	}

	/**
	 * @return list<SettingsRevision>
	 */
	public function findForTarget(
		string $scope,
		int $targetId,
		string $namespace,
		?int $beforeRevision = null,
		?string $kind = null,
		int $limit = 30,
	): array {
		$qb = $this->createQueryBuilder('r')->
			andWhere('r.scope = :scope')->
			andWhere('r.targetId = :targetId')->
			andWhere('r.namespace = :namespace')->
			setParameter('scope', $scope)->
			setParameter('targetId', $targetId)->
			setParameter('namespace', $namespace)->
			orderBy('r.revisionNumber', \SortDirection::Descending)->
			setMaxResults(max(1, min(100, $limit)));

		if (null !== $beforeRevision && $beforeRevision > 0) {
			$qb->andWhere('r.revisionNumber < :before')->setParameter('before', $beforeRevision);
		}
		if (null !== $kind && '' !== trim($kind)) {
			$qb->andWhere('r.kind = :kind')->setParameter('kind', trim($kind));
		}

		/** @var list<SettingsRevision> $rows */
		$rows = $qb->getQuery()->getResult();

		return $rows;
	}

	public function findOneByNumber(string $scope, int $targetId, string $namespace, int $revisionNumber): ?SettingsRevision
	{
		$row = $this->findOneBy([
			'scope' => $scope,
			'targetId' => $targetId,
			'namespace' => $namespace,
			'revisionNumber' => $revisionNumber,
		]);

		return $row instanceof SettingsRevision ? $row : null;
	}

	public function findLatest(string $scope, int $targetId, string $namespace): ?SettingsRevision
	{
		$rows = $this->findForTarget($scope, $targetId, $namespace, null, null, 1);

		return $rows[0] ?? null;
	}
}
