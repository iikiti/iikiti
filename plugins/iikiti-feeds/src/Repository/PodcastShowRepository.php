<?php

declare(strict_types=1);

namespace iikiti\Extension\Feeds\Repository;

use Doctrine\Persistence\ManagerRegistry;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\ObjectRepository;
use iikiti\CMS\Service\DatabaseCacheManager;
use iikiti\Extension\Feeds\Entity\PodcastShow;

/**
 * @extends ObjectRepository<PodcastShow>
 */
class PodcastShowRepository extends ObjectRepository
{
	public function __construct(ManagerRegistry $registry, SiteRegistry $siteRegistry, DatabaseCacheManager $cacheManager)
	{
		parent::__construct($registry, $siteRegistry, $cacheManager, PodcastShow::class);
	}

	/** @return list<PodcastShow> */
	public function findForSite(int $siteId): array
	{
		/** @var list<PodcastShow> $results */
		$results = $this->createQueryBuilder('o', null, ['filterBySite' => false])->
			leftJoin('o.properties', 'p')->
			addSelect('p')->
			andWhere('o.site = :siteId')->
			setParameter('siteId', $siteId)->
			orderBy('o.id', \SortDirection::Ascending)->
			getQuery()->
			getResult();

		return $results;
	}

	public function findBySlugForSite(int $siteId, string $slug): ?PodcastShow
	{
		$normalized = strtolower(trim($slug));
		foreach ($this->findForSite($siteId) as $show) {
			if (strtolower($show->getSlug()) === $normalized) {
				return $show;
			}
		}

		return null;
	}
}
