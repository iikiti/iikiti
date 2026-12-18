<?php

declare(strict_types=1);

namespace iikiti\Extension\SsoOidc\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use iikiti\Extension\SsoOidc\Entity\SsoProvider;

/**
 * @extends ServiceEntityRepository<SsoProvider>
 */
class SsoProviderRepository extends ServiceEntityRepository
{
	public function __construct(ManagerRegistry $registry)
	{
		parent::__construct($registry, SsoProvider::class);
	}

	/**
	 * Returns enabled providers for the given site plus global (`site_id = 0`) providers.
	 *
	 * @return list<SsoProvider>
	 */
	public function findEnabledForSite(?int $siteId): array
	{
		$siteIds = null !== $siteId && $siteId > 0 ? [$siteId, 0] : [0];

		/** @var list<SsoProvider> $results */
		$results = $this->createQueryBuilder('p')->
			andWhere('p.enabled = true')->
			andWhere('p.siteId IN (:siteIds)')->
			setParameter('siteIds', $siteIds)->
			orderBy('p.priority', \SortDirection::Ascending)->
			addOrderBy('p.name', \SortDirection::Ascending)->
			getQuery()->
			getResult();

		return $results;
	}

	/**
	 * Resolves a provider by slug, preferring the site-specific provider over global (`site_id = 0`).
	 */
	public function findEnabledBySlugForSite(string $slug, ?int $siteId): ?SsoProvider
	{
		if (null !== $siteId && $siteId > 0) {
			$siteProvider = $this->findOneBy([
				'siteId' => $siteId,
				'slug' => $slug,
				'enabled' => true,
			]);
			if ($siteProvider instanceof SsoProvider) {
				return $siteProvider;
			}
		}

		return $this->findOneBy([
			'siteId' => 0,
			'slug' => $slug,
			'enabled' => true,
		]);
	}
}
