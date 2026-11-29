<?php

declare(strict_types=1);

namespace iikiti\CMS\Repository\Object;

use Doctrine\Persistence\ManagerRegistry;
use iikiti\CMS\Entity\Object\CustomContentEntry;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\ObjectRepository;
use iikiti\CMS\Service\DatabaseCacheManager;

/**
 * @template-extends ObjectRepository<CustomContentEntry>
 */
class CustomContentEntryRepository extends ObjectRepository
{
	public function __construct(
		ManagerRegistry $registry,
		SiteRegistry $siteRegistry,
		DatabaseCacheManager $cacheManager,
		string $entityClass = CustomContentEntry::class,
	) {
		parent::__construct($registry, $siteRegistry, $cacheManager, $entityClass);
	}

	/** @return list<CustomContentEntry> */
	public function findByContentTypeSlug(string $slug, int $siteId): array
	{
		/** @var list<CustomContentEntry> */
		return $this->createQueryBuilder('e', null, ['filterBySite' => false, 'filterByPublished' => false])
			->leftJoin('e.properties', 'props')
			->addSelect('props')
			->where('e.contentTypeSlug = :slug')
			->andWhere('e.site = :siteId')
			->setParameter('slug', $slug)
			->setParameter('siteId', $siteId)
			->orderBy('e.id', 'DESC')
			->getQuery()
			->getResult();
	}
}
