<?php

declare(strict_types=1);

namespace iikiti\Extension\PrivacyDsar\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use iikiti\Extension\PrivacyDsar\Entity\DsarRequest;

/**
 * @extends ServiceEntityRepository<DsarRequest>
 */
class DsarRequestRepository extends ServiceEntityRepository
{
	public function __construct(ManagerRegistry $registry)
	{
		parent::__construct($registry, DsarRequest::class);
	}

	public function findByUuid(string $uuid): ?DsarRequest
	{
		return $this->findOneBy(['requestUuid' => $uuid]);
	}

	public function findByVerificationTokenHash(string $tokenHash): ?DsarRequest
	{
		return $this->findOneBy(['verificationTokenHash' => $tokenHash]);
	}

	public function findByDownloadTokenHash(string $tokenHash): ?DsarRequest
	{
		return $this->findOneBy(['exportDownloadTokenHash' => $tokenHash]);
	}

	/**
	 * @param list<string> $emailHashes
	 */
	public function findPendingUnverifiedByEmailHashes(int $siteId, string $requestType, array $emailHashes): ?DsarRequest
	{
		if ([] === $emailHashes) {
			return null;
		}

		$result = $this->createQueryBuilder('r')->
			andWhere('r.siteId = :siteId')->
			andWhere('r.requestType = :type')->
			andWhere('r.status = :status')->
			andWhere('r.subjectEmailHash IN (:hashes)')->
			andWhere('r.verificationExpiresAt > :now')->
			setParameter('siteId', $siteId)->
			setParameter('type', $requestType)->
			setParameter('status', DsarRequest::STATUS_PENDING_VERIFICATION)->
			setParameter('hashes', $emailHashes)->
			setParameter('now', new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->
			setMaxResults(1)->
			getQuery()->
			getOneOrNullResult();

		return $result instanceof DsarRequest ? $result : null;
	}

	/**
	 * @return list<DsarRequest>
	 */
	public function listFiltered(?int $siteId = null, ?string $status = null, ?string $requestType = null, bool $overdueOnly = false, int $limit = 100): array
	{
		$qb = $this->createQueryBuilder('r')->
			orderBy('r.createdAt', \SortDirection::Descending)->
			setMaxResults(max(1, min(500, $limit)));

		if (null !== $siteId) {
			$qb->andWhere('r.siteId = :siteId')->setParameter('siteId', $siteId);
		}
		if (null !== $status && '' !== $status) {
			$qb->andWhere('r.status = :status')->setParameter('status', $status);
		}
		if (null !== $requestType && '' !== $requestType) {
			$qb->andWhere('r.requestType = :type')->setParameter('type', $requestType);
		}
		if ($overdueOnly) {
			$qb->andWhere('r.dueAt < :now')->
				andWhere('r.status NOT IN (:terminal)')->
				setParameter('now', new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->
				setParameter('terminal', [
					DsarRequest::STATUS_COMPLETED,
					DsarRequest::STATUS_COMPLETED_WITH_EXCEPTIONS,
					DsarRequest::STATUS_REJECTED,
					DsarRequest::STATUS_CANCELLED,
				]);
		}

		/** @var list<DsarRequest> */
		return $qb->getQuery()->getResult();
	}

	/**
	 * @return list<DsarRequest>
	 */
	public function findBySubjectUser(int $userId, ?int $siteId = null, int $limit = 50): array
	{
		$qb = $this->createQueryBuilder('r')->
			andWhere('r.subjectUserId = :uid')->
			setParameter('uid', $userId)->
			orderBy('r.createdAt', \SortDirection::Descending)->
			setMaxResults(max(1, min(200, $limit)));

		if (null !== $siteId && $siteId > 0) {
			$qb->andWhere('r.siteId = :sid')->setParameter('sid', $siteId);
		}

		/** @var list<DsarRequest> */
		return $qb->getQuery()->getResult();
	}
}
