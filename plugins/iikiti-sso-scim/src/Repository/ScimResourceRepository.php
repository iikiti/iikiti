<?php

declare(strict_types=1);

namespace iikiti\Extension\SsoScim\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\Persistence\ManagerRegistry;
use iikiti\Extension\SsoScim\Entity\ScimResource;

/**
 * @extends ServiceEntityRepository<ScimResource>
 */
class ScimResourceRepository extends ServiceEntityRepository
{
	public function __construct(ManagerRegistry $registry)
	{
		parent::__construct($registry, ScimResource::class);
	}

	public function findOneByClientTypeAndScimId(int $clientId, string $resourceType, string $scimId, bool $forUpdate = false): ?ScimResource
	{
		$qb = $this->createQueryBuilder('r')->
			where('r.clientId = :clientId')->
			andWhere('r.resourceType = :type')->
			andWhere('r.scimId = :scimId')->
			setParameter('clientId', $clientId)->
			setParameter('type', $resourceType)->
			setParameter('scimId', $scimId)->
			setMaxResults(1);

		$query = $qb->getQuery();
		if ($forUpdate) {
			$query->setLockMode(LockMode::PESSIMISTIC_WRITE);
		}

		$result = $query->getOneOrNullResult();

		return $result instanceof ScimResource ? $result : null;
	}

	public function findOneByClientTypeAndCmsObjectId(int $clientId, string $resourceType, int $cmsObjectId): ?ScimResource
	{
		$result = $this->findOneBy([
			'clientId' => $clientId,
			'resourceType' => $resourceType,
			'cmsObjectId' => $cmsObjectId,
		]);

		return $result instanceof ScimResource ? $result : null;
	}

	public function findOneByClientTypeAndExternalId(int $clientId, string $resourceType, string $externalId): ?ScimResource
	{
		$result = $this->findOneBy([
			'clientId' => $clientId,
			'resourceType' => $resourceType,
			'externalId' => $externalId,
		]);

		return $result instanceof ScimResource ? $result : null;
	}

	/**
	 * @return list<ScimResource>
	 */
	public function findByClientAndType(int $clientId, string $resourceType): array
	{
		/** @var list<ScimResource> $results */
		$results = $this->findBy(['clientId' => $clientId, 'resourceType' => $resourceType], ['id' => 'ASC']);

		return $results;
	}

	/**
	 * @return list<ScimResource>
	 */
	public function findAllByCmsObjectId(string $resourceType, int $cmsObjectId): array
	{
		/** @var list<ScimResource> $results */
		$results = $this->findBy(['resourceType' => $resourceType, 'cmsObjectId' => $cmsObjectId], ['id' => 'ASC']);

		return $results;
	}

	/**
	 * @param list<string> $scimIds
	 *
	 * @return list<ScimResource>
	 */
	public function findByClientTypeAndScimIds(int $clientId, string $resourceType, array $scimIds): array
	{
		if ([] === $scimIds) {
			return [];
		}

		/** @var list<ScimResource> $results */
		$results = $this->createQueryBuilder('r')->
			where('r.clientId = :clientId')->
			andWhere('r.resourceType = :type')->
			andWhere('r.scimId IN (:scimIds)')->
			setParameter('clientId', $clientId)->
			setParameter('type', $resourceType)->
			setParameter('scimIds', array_values(array_unique($scimIds)))->
			getQuery()->
			getResult();

		return $results;
	}

	/**
	 * @param list<int> $cmsObjectIds
	 *
	 * @return list<ScimResource>
	 */
	public function findByClientTypeAndCmsObjectIds(int $clientId, string $resourceType, array $cmsObjectIds): array
	{
		if ([] === $cmsObjectIds) {
			return [];
		}

		/** @var list<ScimResource> $results */
		$results = $this->createQueryBuilder('r')->
			where('r.clientId = :clientId')->
			andWhere('r.resourceType = :type')->
			andWhere('r.cmsObjectId IN (:cmsIds)')->
			setParameter('clientId', $clientId)->
			setParameter('type', $resourceType)->
			setParameter('cmsIds', array_values(array_unique($cmsObjectIds)))->
			getQuery()->
			getResult();

		return $results;
	}

	public function isOwnedByOtherClient(string $resourceType, int $cmsObjectId, int $excludeClientId): bool
	{
		$count = (int) $this->createQueryBuilder('r')->
			select('COUNT(r.id)')->
			where('r.resourceType = :type')->
			andWhere('r.cmsObjectId = :cmsId')->
			andWhere('r.clientId != :clientId')->
			andWhere('r.ownsObject = true')->
			setParameter('type', $resourceType)->
			setParameter('cmsId', $cmsObjectId)->
			setParameter('clientId', $excludeClientId)->
			getQuery()->
			getSingleScalarResult();

		return $count > 0;
	}
}
