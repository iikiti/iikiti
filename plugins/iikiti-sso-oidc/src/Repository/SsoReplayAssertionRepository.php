<?php

declare(strict_types=1);

namespace iikiti\Extension\SsoOidc\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use iikiti\Extension\SsoOidc\Entity\SsoReplayAssertion;

/**
 * @extends ServiceEntityRepository<SsoReplayAssertion>
 */
class SsoReplayAssertionRepository extends ServiceEntityRepository
{
	public function __construct(ManagerRegistry $registry)
	{
		parent::__construct($registry, SsoReplayAssertion::class);
	}

	/**
	 * Atomically records an assertion ID hash if not already present.
	 * Returns true if recorded (fresh), false if already seen (replay).
	 */
	public function recordIfFresh(int $providerId, string $assertionId, \DateTimeImmutable $expiresAt): bool
	{
		$hash = hash('sha256', $providerId.':'.$assertionId);
		$conn = $this->getEntityManager()->getConnection();
		$tableName = $conn->quoteSingleIdentifier('sso_replay_assertions');
		$schema = $_ENV['DB_SCHEMA'] ?? $_SERVER['DB_SCHEMA'] ?? getenv('DB_SCHEMA');
		if (\is_string($schema) && '' !== trim($schema) && 1 === preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', trim($schema))) {
			$tableName = $conn->quoteSingleIdentifier(trim($schema)).'.'.$tableName;
		}
		$affected = $conn->executeStatement(
			sprintf('INSERT INTO %s (assertion_hash, expires_at) VALUES (:hash, :expiresAt) ON CONFLICT (assertion_hash) DO NOTHING', $tableName),
			[
				'hash' => $hash,
				'expiresAt' => $expiresAt->format(\DateTimeInterface::ATOM),
			],
		);

		return $affected > 0;
	}

	public function pruneExpired(?\DateTimeImmutable $now = null): int
	{
		$cutoff = $now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

		return $this->createQueryBuilder('r')->
			delete()->
			andWhere('r.expiresAt < :now')->
			setParameter('now', $cutoff)->
			getQuery()->
			execute();
	}
}
