<?php

declare(strict_types=1);

namespace iikiti\Extension\WebPush\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use iikiti\Extension\WebPush\Entity\WebPushTopic;

/**
 * @extends ServiceEntityRepository<WebPushTopic>
 */
class WebPushTopicRepository extends ServiceEntityRepository
{
	public function __construct(ManagerRegistry $registry)
	{
		parent::__construct($registry, WebPushTopic::class);
	}

	/** @return list<WebPushTopic> */
	public function findEnabledForSite(int $siteId): array
	{
		/** @var list<WebPushTopic> $topics */
		$topics = $this->findBy(
			['siteId' => $siteId, 'enabled' => true],
			['name' => 'ASC'],
		);

		return $topics;
	}

	/**
	 * @param list<string> $slugs
	 *
	 * @return list<WebPushTopic>
	 */
	public function findEnabledBySlugs(int $siteId, array $slugs): array
	{
		if ([] === $slugs) {
			return [];
		}

		/** @var list<WebPushTopic> $topics */
		$topics = $this->createQueryBuilder('t')->
			where('t.siteId = :siteId')->
			andWhere('t.enabled = TRUE')->
			andWhere('t.slug IN (:slugs)')->
			setParameter('siteId', $siteId)->
			setParameter('slugs', array_values(array_unique($slugs)))->
			getQuery()->
			getResult();

		return $topics;
	}
}
