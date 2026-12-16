<?php

declare(strict_types=1);

namespace iikiti\CMS\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use iikiti\CMS\Entity\ConnectorEntityLink;

/**
 * @extends ServiceEntityRepository<ConnectorEntityLink>
 */
class ConnectorEntityLinkRepository extends ServiceEntityRepository
{
	public function __construct(ManagerRegistry $registry)
	{
		parent::__construct($registry, ConnectorEntityLink::class);
	}

	public function findByLocal(
		int $siteId,
		string $connectorKey,
		string $localEntityType,
		string $localEntityId,
		string $externalEntityType,
	): ?ConnectorEntityLink {
		return $this->findOneBy([
			'siteId' => $siteId,
			'connectorKey' => $connectorKey,
			'localEntityType' => $localEntityType,
			'localEntityId' => $localEntityId,
			'externalEntityType' => $externalEntityType,
		]);
	}

	public function findByExternal(
		int $siteId,
		string $connectorKey,
		string $externalEntityType,
		string $externalEntityId,
	): ?ConnectorEntityLink {
		return $this->findOneBy([
			'siteId' => $siteId,
			'connectorKey' => $connectorKey,
			'externalEntityType' => $externalEntityType,
			'externalEntityId' => $externalEntityId,
		]);
	}

	/**
	 * Batch-loads links keyed by external_entity_id to avoid N+1 queries in inbound sync loops.
	 *
	 * @param list<string> $externalIds
	 *
	 * @return array<string, ConnectorEntityLink>
	 */
	public function findMapByExternalIds(
		int $siteId,
		string $connectorKey,
		string $externalEntityType,
		array $externalIds,
	): array {
		$ids = array_values(array_unique(array_filter($externalIds, static fn (string $id): bool => '' !== $id)));
		if ([] === $ids) {
			return [];
		}

		/** @var list<ConnectorEntityLink> $rows */
		$rows = $this->createQueryBuilder('l')->
			where('l.siteId = :siteId')->
			andWhere('l.connectorKey = :connectorKey')->
			andWhere('l.externalEntityType = :extType')->
			andWhere('l.externalEntityId IN (:ids)')->
			setParameter('siteId', $siteId)->
			setParameter('connectorKey', $connectorKey)->
			setParameter('extType', $externalEntityType)->
			setParameter('ids', $ids)->
			getQuery()->
			getResult();

		$map = [];
		foreach ($rows as $row) {
			$map[$row->getExternalEntityId()] = $row;
		}

		return $map;
	}

	/**
	 * @param list<int|string> $localEntityIds
	 *
	 * @return list<ConnectorEntityLink>
	 */
	public function findForSubject(int $siteId, string $pluginSlug, array $localEntityIds): array
	{
		if ([] === $localEntityIds) {
			return [];
		}

		/** @var list<ConnectorEntityLink> $rows */
		$rows = $this->createQueryBuilder('l')->
			where('l.siteId = :siteId')->
			andWhere('l.pluginSlug = :pluginSlug')->
			andWhere('l.localEntityId IN (:ids)')->
			setParameter('siteId', $siteId)->
			setParameter('pluginSlug', $pluginSlug)->
			setParameter('ids', array_map('strval', $localEntityIds))->
			getQuery()->
			getResult();

		return $rows;
	}
}
