<?php

declare(strict_types=1);

namespace iikiti\Extension\WebPush\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use iikiti\Extension\WebPush\Entity\WebPushSubscription;

/**
 * @extends ServiceEntityRepository<WebPushSubscription>
 */
class WebPushSubscriptionRepository extends ServiceEntityRepository
{
	public function __construct(ManagerRegistry $registry)
	{
		parent::__construct($registry, WebPushSubscription::class);
	}

	public function findByEndpointHash(int $siteId, string $endpointHash): ?WebPushSubscription
	{
		return $this->findOneBy([
			'siteId' => $siteId,
			'endpointHash' => $endpointHash,
		]);
	}

	public function countActiveForSite(int $siteId): int
	{
		return $this->count([
			'siteId' => $siteId,
			'status' => WebPushSubscription::STATUS_ACTIVE,
		]);
	}
}
