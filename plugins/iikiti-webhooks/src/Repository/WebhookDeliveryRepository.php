<?php

declare(strict_types=1);

namespace iikiti\Extension\Webhooks\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use iikiti\Extension\Webhooks\Entity\WebhookDelivery;

/**
 * @extends ServiceEntityRepository<WebhookDelivery>
 */
class WebhookDeliveryRepository extends ServiceEntityRepository
{
	public function __construct(ManagerRegistry $registry)
	{
		parent::__construct($registry, WebhookDelivery::class);
	}

	public function findOneBySiteAndId(int $siteId, int $id): ?WebhookDelivery
	{
		/** @var ?WebhookDelivery $result */
		$result = $this->createQueryBuilder('d')->
			andWhere('d.siteId = :siteId')->
			andWhere('d.id = :id')->
			setParameter('siteId', $siteId)->
			setParameter('id', $id)->
			getQuery()->
			getOneOrNullResult();

		return $result;
	}

	/**
	 * @param array{
	 *     subscriptionId?: ?int,
	 *     eventType?: ?string,
	 *     status?: ?string,
	 *     from?: ?\DateTimeImmutable,
	 *     to?: ?\DateTimeImmutable,
	 *     page?: int,
	 *     limit?: int
	 * } $filters
	 *
	 * @return array{items: list<WebhookDelivery>, total: int, page: int, limit: int}
	 */
	public function search(int $siteId, array $filters = []): array
	{
		$page = max(1, $filters['page'] ?? 1);
		$limit = min(200, max(1, $filters['limit'] ?? 50));

		$qb = $this->createQueryBuilder('d')->
			andWhere('d.siteId = :siteId')->
			setParameter('siteId', $siteId);

		if (null !== ($filters['subscriptionId'] ?? null)) {
			$qb->andWhere('d.subscriptionId = :subscriptionId')->
				setParameter('subscriptionId', $filters['subscriptionId']);
		}
		if (null !== ($filters['eventType'] ?? null) && '' !== $filters['eventType']) {
			$qb->andWhere('d.eventType = :eventType')->
				setParameter('eventType', $filters['eventType']);
		}
		if (null !== ($filters['status'] ?? null) && '' !== $filters['status']) {
			$qb->andWhere('d.status = :status')->
				setParameter('status', $filters['status']);
		}
		if (($filters['from'] ?? null) instanceof \DateTimeImmutable) {
			$qb->andWhere('d.createdAt >= :from')->
				setParameter('from', $filters['from']);
		}
		if (($filters['to'] ?? null) instanceof \DateTimeImmutable) {
			$qb->andWhere('d.createdAt <= :to')->
				setParameter('to', $filters['to']);
		}

		$countQb = clone $qb;
		$total = (int) $countQb->select('COUNT(d.id)')->getQuery()->getSingleScalarResult();

		/** @var list<WebhookDelivery> $items */
		$items = $qb->orderBy('d.createdAt', \SortDirection::Descending)->
			addOrderBy('d.id', \SortDirection::Descending)->
			setFirstResult(($page - 1) * $limit)->
			setMaxResults($limit)->
			getQuery()->
			getResult();

		return [
			'items' => $items,
			'total' => $total,
			'page' => $page,
			'limit' => $limit,
		];
	}
}
