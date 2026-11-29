<?php

declare(strict_types=1);

namespace iikiti\CMS\Repository\Content;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use iikiti\CMS\Entity\Content\ContentPublishingState;

/**
 * @extends ServiceEntityRepository<ContentPublishingState>
 */
class ContentPublishingStateRepository extends ServiceEntityRepository
{
	public function __construct(ManagerRegistry $registry)
	{
		parent::__construct($registry, ContentPublishingState::class);
	}

	public function findByObjectId(int $objectId): ?ContentPublishingState
	{
		return $this->find($objectId);
	}

	/**
	 * @param list<int> $objectIds
	 *
	 * @return array<int, ContentPublishingState> keyed by object_id
	 */
	public function findMapByObjectIds(array $objectIds): array
	{
		if ([] === $objectIds) {
			return [];
		}

		/** @var list<ContentPublishingState> $rows */
		$rows = $this->createQueryBuilder('s')
			->where('s.objectId IN (:ids)')
			->setParameter('ids', array_values(array_unique(array_map('intval', $objectIds))))
			->getQuery()
			->getResult();

		$map = [];
		foreach ($rows as $row) {
			$map[$row->getObjectId()] = $row;
		}

		return $map;
	}
}
