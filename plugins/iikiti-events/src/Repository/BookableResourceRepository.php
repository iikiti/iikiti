<?php

declare(strict_types=1);

namespace iikiti\Extension\Events\Repository;

use Doctrine\Persistence\ManagerRegistry;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\ObjectRepository;
use iikiti\CMS\Service\DatabaseCacheManager;
use iikiti\Extension\Events\Entity\BookableResource;

/**
 * @extends ObjectRepository<BookableResource>
 */
final class BookableResourceRepository extends ObjectRepository
{
	public function __construct(
		ManagerRegistry $registry,
		SiteRegistry $siteRegistry,
		DatabaseCacheManager $cacheManager,
	) {
		parent::__construct($registry, $siteRegistry, $cacheManager, BookableResource::class);
	}

	public function findBySiteAndSlug(int $siteId, string $slug): ?BookableResource
	{
		$resource = $this->findOneBy([
			'site' => $siteId,
			'slug' => strtolower(trim($slug)),
		]);

		return $resource instanceof BookableResource ? $resource : null;
	}

	/**
	 * @return list<BookableResource>
	 */
	public function findEnabledForSite(int $siteId): array
	{
		/** @var list<BookableResource> $rows */
		$rows = $this->createQueryBuilder('r')->
			andWhere('r.site = :siteId')->
			andWhere('r.enabled = true')->
			setParameter('siteId', $siteId)->
			orderBy('r.id', 'ASC')->
			getQuery()->
			getResult();

		return $rows;
	}
}
