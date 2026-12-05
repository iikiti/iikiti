<?php

declare(strict_types=1);

namespace iikiti\CMS\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use iikiti\CMS\Entity\ConnectedAccountUsage;

/**
 * @extends ServiceEntityRepository<ConnectedAccountUsage>
 */
class ConnectedAccountUsageRepository extends ServiceEntityRepository
{
	public function __construct(ManagerRegistry $registry)
	{
		parent::__construct($registry, ConnectedAccountUsage::class);
	}

	/** @return list<ConnectedAccountUsage> */
	public function findByAccount(int $accountId): array
	{
		/** @var list<ConnectedAccountUsage> $rows */
		$rows = $this->findBy(['accountId' => $accountId], ['siteId' => 'ASC', 'consumerPlugin' => 'ASC', 'id' => 'ASC']);

		return $rows;
	}

	public function countByAccount(int $accountId): int
	{
		return $this->count(['accountId' => $accountId]);
	}
}
