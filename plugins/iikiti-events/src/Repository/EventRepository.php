<?php

declare(strict_types=1);

namespace iikiti\Extension\Events\Repository;

use Doctrine\Persistence\ManagerRegistry;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\ObjectRepository;
use iikiti\CMS\Service\DatabaseCacheManager;
use iikiti\Extension\Events\Entity\Event;

/**
 * @extends ObjectRepository<Event>
 */
final class EventRepository extends ObjectRepository
{
	public function __construct(
		ManagerRegistry $registry,
		SiteRegistry $siteRegistry,
		DatabaseCacheManager $cacheManager,
	) {
		parent::__construct($registry, $siteRegistry, $cacheManager, Event::class);
	}

	public function findBySiteAndSlug(int $siteId, string $slug): ?Event
	{
		$event = $this->findOneBy([
			'site' => $siteId,
			'slug' => strtolower(trim($slug)),
		]);

		return $event instanceof Event ? $event : null;
	}

	/**
	 * @return list<Event>
	 */
	public function findUpcomingForSite(int $siteId, int $limit = 50, int $offset = 0, bool $includePast = false): array
	{
		$qb = $this->createQueryBuilder('e')->
			andWhere('e.site = :siteId')->
			setParameter('siteId', $siteId);

		if (!$includePast) {
			$qb->andWhere('e.endAt >= :now OR e.rrule IS NOT NULL OR e.endAt IS NULL')->
				setParameter('now', new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
		}

		/** @var list<Event> $rows */
		$rows = $qb->orderBy('e.startAt', 'ASC')->
			setMaxResults(max(1, min(200, $limit)))->
			setFirstResult(max(0, $offset))->
			getQuery()->
			getResult();

		return $rows;
	}
}
