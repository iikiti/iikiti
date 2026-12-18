<?php

declare(strict_types=1);

namespace iikiti\CMS\Repository\Content;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use iikiti\CMS\Entity\Content\ContentReleaseItem;

/**
 * @extends ServiceEntityRepository<ContentReleaseItem>
 */
class ContentReleaseItemRepository extends ServiceEntityRepository
{
	public function __construct(ManagerRegistry $registry)
	{
		parent::__construct($registry, ContentReleaseItem::class);
	}

	/** @return list<ContentReleaseItem> */
	public function findForRelease(int $releaseId): array
	{
		/** @var list<ContentReleaseItem> $items */
		$items = $this->createQueryBuilder('i')->
			where('i.releaseId = :releaseId')->
			setParameter('releaseId', $releaseId)->
			orderBy('i.sortOrder', \SortDirection::Ascending)->
			addOrderBy('i.id', \SortDirection::Ascending)->
			getQuery()->
			getResult();

		return $items;
	}

	public function findActiveForTarget(int $siteId, string $adapterKey, string $targetType, int $targetId): ?ContentReleaseItem
	{
		$item = $this->createQueryBuilder('i')->
			where('i.siteId = :siteId')->
			andWhere('i.adapterKey = :adapterKey')->
			andWhere('i.targetType = :targetType')->
			andWhere('i.targetId = :targetId')->
			andWhere('i.isActive = true')->
			setParameter('siteId', $siteId)->
			setParameter('adapterKey', strtolower(trim($adapterKey)))->
			setParameter('targetType', strtolower(trim($targetType)))->
			setParameter('targetId', $targetId)->
			getQuery()->
			getOneOrNullResult();

		return $item instanceof ContentReleaseItem ? $item : null;
	}

	public function countForRelease(int $releaseId): int
	{
		return (int) $this->createQueryBuilder('i')->
			select('COUNT(i.id)')->
			where('i.releaseId = :releaseId')->
			setParameter('releaseId', $releaseId)->
			getQuery()->
			getSingleScalarResult();
	}

	/**
	 * @param list<int> $releaseIds
	 *
	 * @return array<int, int>
	 */
	public function countByReleaseIds(array $releaseIds): array
	{
		if ([] === $releaseIds) {
			return [];
		}

		$rows = $this->createQueryBuilder('i')->
			select('i.releaseId AS releaseId, COUNT(i.id) AS cnt')->
			where('i.releaseId IN (:ids)')->
			setParameter('ids', $releaseIds)->
			groupBy('i.releaseId')->
			getQuery()->
			getArrayResult();

		$counts = [];
		foreach ($rows as $row) {
			$counts[(int) $row['releaseId']] = (int) $row['cnt'];
		}

		return $counts;
	}
}
