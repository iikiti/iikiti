<?php

declare(strict_types=1);

namespace iikiti\CMS\Repository\Object;

use Doctrine\Persistence\ManagerRegistry;
use iikiti\CMS\Entity\Object\ContentTypeDefinition;
use iikiti\CMS\Entity\ObjectProperty;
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
		$qb = $this->createQueryBuilder('ct', null, ['filterBySite' => false, 'filterByPublished' => false])->
			leftJoin('ct.properties', 'props')->
			addSelect('props')->
			orderBy('ct.id', \SortDirection::Ascending);

		/** @var list<ContentTypeDefinition> */
		return $this->_executeAndCache($qb, [
			'operation' => 'findAllWithProperties',
			'dependentClasses' => [ObjectProperty::class],
			'options' => [
				'filterBySite' => false,
				'filterByPublished' => false,
				'cacheTTL' => $this->getBootstrapCacheTtl(),
			],
		]);
	}

	/** @return list<ContentTypeDefinition> */
	public function findAvailableForSite(int $siteId): array
	{
		$qb = $this->createQueryBuilder('ct', null, ['filterBySite' => false, 'filterByPublished' => false])->
			leftJoin('ct.properties', 'props')->
			addSelect('props')->
			where('ct.site IN (:siteIds)')->
			setParameter('siteIds', [$siteId, 0])->
			orderBy('ct.id', \SortDirection::Ascending);

		/** @var list<ContentTypeDefinition> */
		return $this->_executeAndCache($qb, [
			'operation' => 'findAvailableForSite',
			'siteId' => $siteId,
			'dependentClasses' => [ObjectProperty::class],
			'options' => [
				'filterBySite' => false,
				'filterByPublished' => false,
				'cacheTTL' => $this->getBootstrapCacheTtl(),
			],
		]);
	}

	public function findBySlugForSite(string $slug, int $siteId): ?ContentTypeDefinition
	{
		$qb = $this->createQueryBuilder('ct', null, ['filterBySite' => false, 'filterByPublished' => false])->
			leftJoin('ct.properties', 'props')->
			addSelect('props')->
			where('ct.slug = :slug')->
			andWhere('ct.site IN (:siteIds)')->
			orderBy('ct.site', 'DESC')->
			setParameter('slug', $slug)->
			setParameter('siteIds', [$siteId, 0]);

		/** @var list<ContentTypeDefinition> $results */
		$results = $this->_executeAndCache($qb, [
			'operation' => 'findBySlugForSite',
			'slug' => $slug,
			'siteId' => $siteId,
			'dependentClasses' => [ObjectProperty::class],
			'options' => [
				'filterBySite' => false,
				'filterByPublished' => false,
				'cacheTTL' => $this->getBootstrapCacheTtl(),
			],
		]);

		return $results[0] ?? null;
	}
}
