<?php

declare(strict_types=1);

namespace iikiti\CMS\Repository\StaticExport;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use iikiti\CMS\Entity\StaticExport\StaticExportBuild;

/**
 * @extends ServiceEntityRepository<StaticExportBuild>
 */
class StaticExportBuildRepository extends ServiceEntityRepository
{
	public function __construct(ManagerRegistry $registry)
	{
		parent::__construct($registry, StaticExportBuild::class);
	}

	/** @return list<StaticExportBuild> */
	public function findRecentForSite(int $siteId, int $limit = 50): array
	{
		/** @var list<StaticExportBuild> $rows */
		$rows = $this->createQueryBuilder('b')->
			andWhere('b.siteId = :siteId')->
			setParameter('siteId', $siteId)->
			orderBy('b.createdAt', 'DESC')->
			addOrderBy('b.id', 'DESC')->
			setMaxResults(max(1, min(100, $limit)))->
			getQuery()->
			getResult();

		return $rows;
	}

	public function findPendingDebounced(int $siteId, int $targetId): ?StaticExportBuild
	{
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

		$result = $this->createQueryBuilder('b')->
			andWhere('b.siteId = :siteId')->
			andWhere('b.targetId = :targetId')->
			andWhere('b.status = :status')->
			andWhere('b.debounceUntil > :now')->
			setParameter('siteId', $siteId)->
			setParameter('targetId', $targetId)->
			setParameter('status', StaticExportBuild::STATUS_QUEUED)->
			setParameter('now', $now)->
			orderBy('b.id', 'DESC')->
			setMaxResults(1)->
			getQuery()->
			getOneOrNullResult();

		return $result instanceof StaticExportBuild ? $result : null;
	}
}
