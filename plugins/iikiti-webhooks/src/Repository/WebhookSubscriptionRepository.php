<?php

declare(strict_types=1);

namespace iikiti\Extension\Webhooks\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use iikiti\Extension\Webhooks\Entity\WebhookSubscription;

/**
 * @extends ServiceEntityRepository<WebhookSubscription>
 */
class WebhookSubscriptionRepository extends ServiceEntityRepository
{
	public function __construct(ManagerRegistry $registry)
	{
		parent::__construct($registry, WebhookSubscription::class);
	}

	/**
	 * @return list<WebhookSubscription>
	 */
	public function findBySite(int $siteId, ?bool $enabled = null): array
	{
		$qb = $this->createQueryBuilder('s')->
			andWhere('s.siteId = :siteId')->
			setParameter('siteId', $siteId)->
			orderBy('s.id', \SortDirection::Descending);

		if (null !== $enabled) {
			$qb->andWhere('s.enabled = :enabled')->
				setParameter('enabled', $enabled);
		}

		/** @var list<WebhookSubscription> $result */
		$result = $qb->getQuery()->getResult();

		return $result;
	}

	public function findOneBySiteAndId(int $siteId, int $id): ?WebhookSubscription
	{
		/** @var ?WebhookSubscription $result */
		$result = $this->createQueryBuilder('s')->
			andWhere('s.siteId = :siteId')->
			andWhere('s.id = :id')->
			setParameter('siteId', $siteId)->
			setParameter('id', $id)->
			getQuery()->
			getOneOrNullResult();

		return $result;
	}
}
