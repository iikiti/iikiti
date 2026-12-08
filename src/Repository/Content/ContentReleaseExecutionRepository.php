<?php

declare(strict_types=1);

namespace iikiti\CMS\Repository\Content;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use iikiti\CMS\Entity\Content\ContentReleaseExecution;

/**
 * @extends ServiceEntityRepository<ContentReleaseExecution>
 */
class ContentReleaseExecutionRepository extends ServiceEntityRepository
{
	public function __construct(ManagerRegistry $registry)
	{
		parent::__construct($registry, ContentReleaseExecution::class);
	}

	/** @return list<ContentReleaseExecution> */
	public function findForRelease(int $releaseId, int $limit = 20): array
	{
		/** @var list<ContentReleaseExecution> $rows */
		$rows = $this->createQueryBuilder('e')->
			where('e.releaseId = :releaseId')->
			setParameter('releaseId', $releaseId)->
			orderBy('e.startedAt', 'DESC')->
			addOrderBy('e.id', 'DESC')->
			setMaxResults(max(1, min(100, $limit)))->
			getQuery()->
			getResult();

		return $rows;
	}
}
