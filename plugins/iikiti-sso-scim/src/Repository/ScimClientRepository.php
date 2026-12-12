<?php

declare(strict_types=1);

namespace iikiti\Extension\SsoScim\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use iikiti\Extension\SsoScim\Entity\ScimClient;

/**
 * @extends ServiceEntityRepository<ScimClient>
 */
class ScimClientRepository extends ServiceEntityRepository
{
	public function __construct(ManagerRegistry $registry)
	{
		parent::__construct($registry, ScimClient::class);
	}

	public function findByActiveTokenHash(string $tokenHash, \DateTimeImmutable $now): ?ScimClient
	{
		$client = $this->createQueryBuilder('c')->
			where('c.tokenHash = :hash')->
			orWhere('(c.previousTokenHash = :hash AND c.previousTokenExpiresAt IS NOT NULL AND c.previousTokenExpiresAt > :now)')->
			setParameter('hash', $tokenHash)->
			setParameter('now', $now)->
			setMaxResults(1)->
			getQuery()->
			getOneOrNullResult();

		return $client instanceof ScimClient ? $client : null;
	}

	/**
	 * @return list<ScimClient>
	 */
	public function findBySiteId(int $siteId): array
	{
		/** @var list<ScimClient> $results */
		$results = $this->findBy(['siteId' => $siteId], ['id' => 'ASC']);

		return $results;
	}

	/**
	 * @return list<ScimClient>
	 */
	public function findEnabledBySsoProviderId(int $providerId): array
	{
		/** @var list<ScimClient> $results */
		$results = $this->findBy(['ssoProviderId' => $providerId, 'enabled' => true], ['id' => 'ASC']);

		return $results;
	}
}
