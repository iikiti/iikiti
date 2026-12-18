<?php

declare(strict_types=1);

namespace iikiti\Extension\EditorialComments\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use iikiti\Extension\EditorialComments\Entity\EditorialComment;

/**
 * @extends ServiceEntityRepository<EditorialComment>
 */
final class EditorialCommentRepository extends ServiceEntityRepository
{
	public function __construct(ManagerRegistry $registry)
	{
		parent::__construct($registry, EditorialComment::class);
	}

	/**
	 * Batch-loads all comments for the given thread IDs ordered chronologically.
	 *
	 * @param list<int> $threadIds
	 *
	 * @return array<int, list<EditorialComment>>
	 */
	public function findGroupedByThreadIds(array $threadIds): array
	{
		if ([] === $threadIds) {
			return [];
		}

		/** @var list<EditorialComment> $rows */
		$rows = $this->createQueryBuilder('c')->
			where('IDENTITY(c.thread) IN (:threadIds)')->
			setParameter('threadIds', $threadIds)->
			orderBy('c.createdAt', 'ASC')->
			addOrderBy('c.id', 'ASC')->
			getQuery()->
			getResult();

		$grouped = [];
		foreach ($rows as $row) {
			$threadId = $row->getThread()->getId();
			if (null === $threadId) {
				continue;
			}
			$grouped[$threadId][] = $row;
		}

		return $grouped;
	}
}
