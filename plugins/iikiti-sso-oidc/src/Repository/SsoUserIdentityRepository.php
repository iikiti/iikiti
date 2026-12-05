<?php

declare(strict_types=1);

namespace iikiti\Extension\SsoOidc\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use iikiti\Extension\SsoOidc\Entity\SsoUserIdentity;

/**
 * @extends ServiceEntityRepository<SsoUserIdentity>
 */
class SsoUserIdentityRepository extends ServiceEntityRepository
{
	public function __construct(ManagerRegistry $registry)
	{
		parent::__construct($registry, SsoUserIdentity::class);
	}

	public function findByProviderAndSubject(int $providerId, string $externalSubject): ?SsoUserIdentity
	{
		return $this->findOneBy([
			'providerId' => $providerId,
			'externalSubject' => $externalSubject,
		]);
	}

	/**
	 * @return list<SsoUserIdentity>
	 */
	public function findByProviderId(int $providerId): array
	{
		return $this->findBy(['providerId' => $providerId], ['createdAt' => 'DESC']);
	}
}
