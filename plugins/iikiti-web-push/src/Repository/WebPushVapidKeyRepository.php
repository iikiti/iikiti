<?php

declare(strict_types=1);

namespace iikiti\Extension\WebPush\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use iikiti\Extension\WebPush\Entity\WebPushVapidKey;

/**
 * @extends ServiceEntityRepository<WebPushVapidKey>
 */
class WebPushVapidKeyRepository extends ServiceEntityRepository
{
	public function __construct(ManagerRegistry $registry)
	{
		parent::__construct($registry, WebPushVapidKey::class);
	}

	public function findActiveForSite(int $siteId): ?WebPushVapidKey
	{
		return $this->findOneBy([
			'siteId' => $siteId,
			'status' => WebPushVapidKey::STATUS_ACTIVE,
		]);
	}

	/** @return list<WebPushVapidKey> */
	public function findUsableForSite(int $siteId): array
	{
		/** @var list<WebPushVapidKey> $keys */
		$keys = $this->createQueryBuilder('k')->
			where('k.siteId = :siteId')->
			andWhere('k.status IN (:statuses)')->
			setParameter('siteId', $siteId)->
			setParameter('statuses', [WebPushVapidKey::STATUS_ACTIVE, WebPushVapidKey::STATUS_RETIRING])->
			orderBy('k.id', 'DESC')->
			getQuery()->
			getResult();

		return $keys;
	}
}
