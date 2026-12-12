<?php

declare(strict_types=1);

namespace iikiti\Extension\PrivacyDsar\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use iikiti\Extension\PrivacyDsar\Entity\DsarRetentionPolicy;

/**
 * @extends ServiceEntityRepository<DsarRetentionPolicy>
 */
class DsarRetentionPolicyRepository extends ServiceEntityRepository
{
	public function __construct(ManagerRegistry $registry)
	{
		parent::__construct($registry, DsarRetentionPolicy::class);
	}

	/**
	 * @return list<DsarRetentionPolicy>
	 */
	public function findForSite(int $siteId): array
	{
		return $this->findBy(['siteId' => $siteId], ['contributorKey' => 'ASC', 'categoryKey' => 'ASC']);
	}

	public function findOneByKey(int $siteId, string $contributorKey, string $categoryKey): ?DsarRetentionPolicy
	{
		return $this->findOneBy([
			'siteId' => $siteId,
			'contributorKey' => $contributorKey,
			'categoryKey' => $categoryKey,
		]);
	}
}
