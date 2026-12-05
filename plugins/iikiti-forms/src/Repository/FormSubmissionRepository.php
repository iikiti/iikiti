<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use iikiti\Extension\Forms\Entity\FormSubmission;

/**
 * @extends ServiceEntityRepository<FormSubmission>
 */
class FormSubmissionRepository extends ServiceEntityRepository
{
	public function __construct(ManagerRegistry $registry)
	{
		parent::__construct($registry, FormSubmission::class);
	}

	public function countRecentByContentHash(int $siteId, string $contentHash, int $windowSeconds = 600): int
	{
		$since = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify(sprintf('-%d seconds', max(10, $windowSeconds)));

		return (int) $this->createQueryBuilder('s')->
			select('COUNT(s.id)')->
			andWhere('s.siteId = :siteId')->
			andWhere('s.contentHash = :hash')->
			andWhere('s.createdAt >= :since')->
			setParameter('siteId', $siteId)->
			setParameter('hash', $contentHash)->
			setParameter('since', $since)->
			getQuery()->
			getSingleScalarResult();
	}
}
