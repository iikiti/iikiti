<?php

declare(strict_types=1);

namespace iikiti\CMS\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use iikiti\CMS\Entity\ConnectorBinding;

/**
 * @extends ServiceEntityRepository<ConnectorBinding>
 */
class ConnectorBindingRepository extends ServiceEntityRepository
{
	public function __construct(ManagerRegistry $registry)
	{
		parent::__construct($registry, ConnectorBinding::class);
	}

	/** @return list<ConnectorBinding> */
	public function findBySite(int $siteId, ?string $connectorKey = null): array
	{
		$criteria = ['siteId' => $siteId];
		if (null !== $connectorKey && '' !== $connectorKey) {
			$criteria['connectorKey'] = $connectorKey;
		}

		return $this->findBy($criteria, ['id' => 'DESC']);
	}

	/** @return list<ConnectorBinding> */
	public function findEnabledBySiteAndConnector(int $siteId, string $connectorKey): array
	{
		return $this->findBy([
			'siteId' => $siteId,
			'connectorKey' => $connectorKey,
			'enabled' => true,
		], ['id' => 'ASC']);
	}

	/** @return list<ConnectorBinding> */
	public function findEnabledByPlugin(?int $siteId, string $pluginSlug): array
	{
		$criteria = ['pluginSlug' => $pluginSlug, 'enabled' => true];
		if (null !== $siteId) {
			$criteria['siteId'] = $siteId;
		}

		return $this->findBy($criteria, ['id' => 'ASC']);
	}

	/** @return list<ConnectorBinding> */
	public function findAllEnabledInbound(?int $siteId = null, ?string $pluginSlug = null): array
	{
		$qb = $this->createQueryBuilder('b')->
			where('b.enabled = true')->
			andWhere('b.direction IN (:directions)')->
			setParameter('directions', [ConnectorBinding::DIRECTION_INBOUND, ConnectorBinding::DIRECTION_BIDIRECTIONAL])->
			orderBy('b.id', \SortDirection::Ascending);

		if (null !== $siteId) {
			$qb->andWhere('b.siteId = :siteId')->setParameter('siteId', $siteId);
		}
		if (null !== $pluginSlug && '' !== $pluginSlug) {
			$qb->andWhere('b.pluginSlug = :pluginSlug')->setParameter('pluginSlug', $pluginSlug);
		}

		/** @var list<ConnectorBinding> $rows */
		$rows = $qb->getQuery()->getResult();

		return $rows;
	}
}
