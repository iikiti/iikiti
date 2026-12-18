<?php

declare(strict_types=1);

namespace iikiti\Extension\Webhooks\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use iikiti\Extension\Webhooks\Entity\WebhookDeliveryAttempt;

/**
 * @extends ServiceEntityRepository<WebhookDeliveryAttempt>
 */
class WebhookDeliveryAttemptRepository extends ServiceEntityRepository
{
	public function __construct(ManagerRegistry $registry)
	{
		parent::__construct($registry, WebhookDeliveryAttempt::class);
	}

	/**
	 * @return list<WebhookDeliveryAttempt>
	 */
	public function findByDelivery(int $deliveryId): array
	{
		/** @var list<WebhookDeliveryAttempt> $result */
		$result = $this->createQueryBuilder('a')->
			andWhere('a.deliveryId = :deliveryId')->
			setParameter('deliveryId', $deliveryId)->
			orderBy('a.attemptNumber', \SortDirection::Ascending)->
			addOrderBy('a.id', \SortDirection::Ascending)->
			getQuery()->
			getResult();

		return $result;
	}
}
