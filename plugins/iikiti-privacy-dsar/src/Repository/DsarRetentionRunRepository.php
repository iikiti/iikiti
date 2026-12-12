<?php

declare(strict_types=1);

namespace iikiti\Extension\PrivacyDsar\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use iikiti\Extension\PrivacyDsar\Entity\DsarRetentionRun;

/**
 * @extends ServiceEntityRepository<DsarRetentionRun>
 */
class DsarRetentionRunRepository extends ServiceEntityRepository
{
	public function __construct(ManagerRegistry $registry)
	{
		parent::__construct($registry, DsarRetentionRun::class);
	}

	/**
	 * @return list<DsarRetentionRun>
	 */
	public function findRecent(?int $siteId = null, int $limit = 50): array
	{
		$criteria = null !== $siteId ? ['siteId' => $siteId] : [];

		return $this->findBy($criteria, ['startedAt' => 'DESC'], max(1, min(200, $limit)));
	}
}
