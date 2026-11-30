<?php

declare(strict_types=1);

namespace iikiti\CMS\Repository\Object;

use Doctrine\Persistence\ManagerRegistry;
use iikiti\CMS\Entity\Object\ContentTypeDefinition;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\ObjectRepository;
use iikiti\CMS\Service\DatabaseCacheManager;

/**
 * @template-extends ObjectRepository<ContentTypeDefinition>
 */
class ContentTypeDefinitionRepository extends ObjectRepository
{
	public function __construct(
		ManagerRegistry $registry,
		SiteRegistry $siteRegistry,
		DatabaseCacheManager $cacheManager,
		string $entityClass = ContentTypeDefinition::class,
	) {
		parent::__construct($registry, $siteRegistry, $cacheManager, $entityClass);
	}

	/** @return list<ContentTypeDefinition> */
	public function findAllWithProperties(): array
	{
		/** @var list<ContentTypeDefinition> */
		return $this->createQueryBuilder('ct', null, ['filterBySite' => false, 'filterByPublished' => false])
			->leftJoin('ct.properties', 'props')
			->addSelect('props')
			->orderBy('ct.id', 'ASC')
			->getQuery()
			->getResult();
	}

	/** @return list<ContentTypeDefinition> */
	public function findAvailableForSite(int $siteId): array
	{
		/** @var list<ContentTypeDefinition> */
		return $this->createQueryBuilder('ct', null, ['filterBySite' => false, 'filterByPublished' => false])
			->leftJoin('ct.properties', 'props')
			->addSelect('props')
			->where('ct.site IN (:siteIds)')
			->setParameter('siteIds', [$siteId, 0])
			->orderBy('ct.id', 'ASC')
			->getQuery()
			->getResult();
	}

	public function findBySlugForSite(string $slug, int $siteId): ?ContentTypeDefinition
	{
		$results = $this->createQueryBuilder('ct', null, ['filterBySite' => false, 'filterByPublished' => false])
			->leftJoin('ct.properties', 'props')
			->addSelect('props')
			->where('ct.slug = :slug')
			->andWhere('ct.site IN (:siteIds)')
			->setParameter('slug', $slug)
			->setParameter('siteIds', [$siteId, 0])
			->getQuery()
			->getResult();

		return $results[0] ?? null;
	}
}
