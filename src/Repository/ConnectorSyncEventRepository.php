<?php

declare(strict_types=1);

namespace iikiti\CMS\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\ConnectorSyncEvent;

/**
 * @extends ServiceEntityRepository<ConnectorSyncEvent>
 */
class ConnectorSyncEventRepository extends ServiceEntityRepository
{
	public function __construct(
		ManagerRegistry $registry,
		private readonly DatabaseTableNameResolver $tableNames,
	) {
		parent::__construct($registry, ConnectorSyncEvent::class);
	}

	public function findByIdempotency(int $siteId, string $connectorKey, string $direction, string $idempotencyKey): ?ConnectorSyncEvent
	{
		return $this->findOneBy([
			'siteId' => $siteId,
			'connectorKey' => $connectorKey,
			'direction' => $direction,
			'idempotencyKey' => $idempotencyKey,
		]);
	}

	/**
	 * Atomically inserts a queued sync event if absent (PostgreSQL ON CONFLICT DO NOTHING)
	 * without ever closing Doctrine's EntityManager on concurrent duplicate deliveries.
	 *
	 * @return bool true if inserted (first delivery), false if duplicate
	 */
	public function insertIfAbsent(
		int $siteId,
		string $pluginSlug,
		string $connectorKey,
		string $direction,
		string $eventKey,
		string $idempotencyKey,
	): bool {
		$table = $this->tableNames->resolve('connector_sync_events');
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->format('Y-m-d H:i:sP');

		$affected = (int) $this->getEntityManager()->getConnection()->executeStatement(
			sprintf(
				'INSERT INTO %s (site_id, plugin_slug, connector_key, direction, event_key, idempotency_key, status, attempt_count, created_at)
				 VALUES (:siteId, :pluginSlug, :connectorKey, :direction, :eventKey, :idempotencyKey, :status, 0, :createdAt)
				 ON CONFLICT (site_id, connector_key, direction, idempotency_key) DO NOTHING',
				$table,
			),
			[
				'siteId' => $siteId,
				'pluginSlug' => mb_substr(trim($pluginSlug), 0, 80),
				'connectorKey' => mb_substr(trim($connectorKey), 0, 64),
				'direction' => mb_substr(trim($direction), 0, 16),
				'eventKey' => mb_substr(trim($eventKey), 0, 80),
				'idempotencyKey' => mb_substr(trim($idempotencyKey), 0, 191),
				'status' => ConnectorSyncEvent::STATUS_QUEUED,
				'createdAt' => $now,
			],
		);

		return $affected > 0;
	}

	/** @return list<ConnectorSyncEvent> */
	public function findRecentBySite(int $siteId, ?string $connectorKey = null, int $limit = 50): array
	{
		$qb = $this->createQueryBuilder('e')->
			where('e.siteId = :siteId')->
			setParameter('siteId', $siteId)->
			orderBy('e.createdAt', \SortDirection::Descending)->
			setMaxResults(max(1, min(200, $limit)));

		if (null !== $connectorKey && '' !== $connectorKey) {
			$qb->andWhere('e.connectorKey = :connectorKey')->setParameter('connectorKey', $connectorKey);
		}

		/** @var list<ConnectorSyncEvent> $rows */
		$rows = $qb->getQuery()->getResult();

		return $rows;
	}

	public function pruneOlderThan(\DateTimeImmutable $cutoff): int
	{
		return $this->createQueryBuilder('e')->
			delete()->
			where('e.createdAt < :cutoff')->
			setParameter('cutoff', $cutoff)->
			getQuery()->
			execute();
	}
}
