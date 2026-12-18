<?php

declare(strict_types=1);

namespace iikiti\Extension\MfaWebauthn\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use iikiti\Extension\MfaWebauthn\Entity\WebauthnCredential;

/**
 * @extends ServiceEntityRepository<WebauthnCredential>
 */
class WebauthnCredentialRepository extends ServiceEntityRepository
{
	public function __construct(ManagerRegistry $registry)
	{
		parent::__construct($registry, WebauthnCredential::class);
	}

	/**
	 * @return list<WebauthnCredential>
	 */
	public function findActiveByUserId(int $userId): array
	{
		/** @var list<WebauthnCredential> $results */
		$results = $this->createQueryBuilder('c')->
			andWhere('c.userId = :userId')->
			andWhere('c.revokedAt IS NULL')->
			setParameter('userId', $userId)->
			orderBy('c.createdAt', \SortDirection::Ascending)->
			getQuery()->
			getResult();

		return $results;
	}

	public function countActiveByUserId(int $userId): int
	{
		return (int) $this->createQueryBuilder('c')->
			select('COUNT(c.id)')->
			andWhere('c.userId = :userId')->
			andWhere('c.revokedAt IS NULL')->
			setParameter('userId', $userId)->
			getQuery()->
			getSingleScalarResult();
	}

	public function findActiveByCredentialId(string $credentialId): ?WebauthnCredential
	{
		$hash = hash('sha256', $credentialId);

		return $this->findOneBy([
			'credentialIdHash' => $hash,
			'revokedAt' => null,
		]);
	}

	public function findAnyByCredentialId(string $credentialId): ?WebauthnCredential
	{
		return $this->findOneBy([
			'credentialIdHash' => hash('sha256', $credentialId),
		]);
	}

	public function findUserHandleForUser(int $userId): ?string
	{
		$credential = $this->findOneBy(['userId' => $userId], ['createdAt' => 'ASC']);

		return $credential?->getUserHandle();
	}
}
