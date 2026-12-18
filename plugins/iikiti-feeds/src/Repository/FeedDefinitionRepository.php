<?php

declare(strict_types=1);

namespace iikiti\Extension\Feeds\Repository;

use Doctrine\Persistence\ManagerRegistry;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\ObjectRepository;
use iikiti\CMS\Service\DatabaseCacheManager;
use iikiti\Extension\Feeds\Entity\FeedDefinition;

/**
 * @extends ObjectRepository<FeedDefinition>
 */
class FeedDefinitionRepository extends ObjectRepository
{
	public function __construct(ManagerRegistry $registry, SiteRegistry $siteRegistry, DatabaseCacheManager $cacheManager)
	{
		parent::__construct($registry, $siteRegistry, $cacheManager, FeedDefinition::class);
	}

	/** @return list<FeedDefinition> */
	public function findForSite(int $siteId): array
	{
		/** @var list<FeedDefinition> $results */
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

	public function findBySlugForSite(int $siteId, string $slug): ?FeedDefinition
	{
		$normalized = strtolower(trim($slug));
		foreach ($this->findForSite($siteId) as $feed) {
			if (strtolower($feed->getSlug()) === $normalized) {
				return $feed;
			}
		}

		return null;
	}
}
