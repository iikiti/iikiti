<?php

declare(strict_types=1);

namespace iikiti\Extension\Comments\Repository;

use Doctrine\Persistence\ManagerRegistry;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\ObjectRepository;
use iikiti\CMS\Service\DatabaseCacheManager;
use iikiti\Extension\Comments\Entity\Comment;

/**
 * @extends ObjectRepository<Comment>
 */
class CommentRepository extends ObjectRepository
{
	public function __construct(
		ManagerRegistry $registry,
		SiteRegistry $siteRegistry,
		DatabaseCacheManager $cacheManager,
	) {
		parent::__construct($registry, $siteRegistry, $cacheManager, Comment::class);
	}

	/**
	 * Returns paginated root comments for a target object, including soft-deleted
	 * root tombstones ONLY when they have at least one approved descendant.
	 *
	 * @return list<Comment>
	 */
	public function findApprovedRootsForTarget(
		int $siteId,
		int $targetId,
		int $page = 1,
		int $perPage = 25,
		string $sort = 'asc',
	): array {
		$direction = 'desc' === strtolower($sort) ? \SortDirection::Descending : \SortDirection::Ascending;
		$page = max(1, $page);
		$perPage = max(1, min(100, $perPage));

		$qb = $this->createQueryBuilder('c', ['filterByPublished' => false]);
		$qb->where('c.siteId = :siteId')->
			andWhere('c.targetId = :targetId')->
			andWhere('c.parentId IS NULL')->
			andWhere(
				'(c.publishState = :approved AND c.deletedAt IS NULL) OR '.
				'(c.publishState = :deleted AND EXISTS ('.
				'SELECT 1 FROM '.Comment::class.' r '.
				'WHERE r.siteId = :siteId AND r.rootId = c.id AND r.publishState = :approved AND r.deletedAt IS NULL'.
				'))'
			)->
			setParameter('siteId', $siteId)->
			setParameter('targetId', (string) $targetId)->
			setParameter('approved', Comment::STATUS_APPROVED)->
			setParameter('deleted', Comment::STATUS_DELETED)->
			orderBy('c.createdDate', $direction)->
			addOrderBy('c.id', $direction)->
			setFirstResult(($page - 1) * $perPage)->
			setMaxResults($perPage);

		/** @var list<Comment> $rows */
		$rows = $qb->getQuery()->getResult();

		return $rows;
	}

	/**
	 * Loads all approved replies (and soft-deleted intermediate tombstones) for
	 * a set of root comment IDs in a single query.
	 *
	 * @param list<int> $rootIds
	 *
	 * @return list<Comment>
	 */
	public function findApprovedRepliesByRootIds(int $siteId, array $rootIds): array
	{
		if ([] === $rootIds) {
			return [];
		}

		$rootIdStrings = array_map(static fn (int $id): string => (string) $id, $rootIds);

		$qb = $this->createQueryBuilder('c', ['filterByPublished' => false]);
		$qb->where('c.siteId = :siteId')->
			andWhere('c.rootId IN (:rootIds)')->
			andWhere('(c.publishState = :approved AND c.deletedAt IS NULL) OR c.publishState = :deleted')->
			setParameter('siteId', $siteId)->
			setParameter('rootIds', $rootIdStrings)->
			setParameter('approved', Comment::STATUS_APPROVED)->
			setParameter('deleted', Comment::STATUS_DELETED)->
			orderBy('c.createdDate', \SortDirection::Ascending)->
			addOrderBy('c.id', \SortDirection::Ascending);

		/** @var list<Comment> $rows */
		$rows = $qb->getQuery()->getResult();

		return $rows;
	}

	public function countApprovedForTarget(int $siteId, int $targetId): int
	{
		$qb = $this->createQueryBuilder('c', ['filterByPublished' => false]);
		$qb->select('COUNT(c.id)')->
			where('c.siteId = :siteId')->
			andWhere('c.targetId = :targetId')->
			andWhere('c.publishState = :approved')->
			andWhere('c.deletedAt IS NULL')->
			setParameter('siteId', $siteId)->
			setParameter('targetId', (string) $targetId)->
			setParameter('approved', Comment::STATUS_APPROVED);

		return (int) $qb->getQuery()->getSingleScalarResult();
	}

	public function findForSiteUnfiltered(int $siteId, int $commentId): ?Comment
	{
		$qb = $this->createQueryBuilder('c', ['filterByPublished' => false]);
		$qb->where('c.siteId = :siteId')->
			andWhere('c.id = :id')->
			setParameter('siteId', $siteId)->
			setParameter('id', (string) $commentId)->
			setMaxResults(1);

		$result = $qb->getQuery()->getOneOrNullResult();

		return $result instanceof Comment ? $result : null;
	}

	/**
	 * Checks whether the given logged-in user (by creator_id > 0) or anonymous
	 * visitor (by normalized email) has at least one non-deleted approved comment
	 * on the same site.
	 */
	public function hasPriorApprovedComment(int $siteId, ?int $userId, ?string $normalizedEmail): bool
	{
		$qb = $this->createQueryBuilder('c', ['filterByPublished' => false]);
		$qb->select('1')->
			where('c.siteId = :siteId')->
			andWhere('c.publishState = :approved')->
			andWhere('c.deletedAt IS NULL')->
			setParameter('siteId', $siteId)->
			setParameter('approved', Comment::STATUS_APPROVED)->
			setMaxResults(1);

		if (null !== $userId && $userId > 0) {
			$qb->andWhere('c.creatorId = :creatorId')->
				setParameter('creatorId', (string) $userId);
		} elseif (null !== $normalizedEmail && '' !== trim($normalizedEmail)) {
			// Restrict anonymous email matching to guest comments (creatorId = 0)
			// so unverified guest input cannot spoof authenticated users/moderators.
			$qb->andWhere('c.creatorId = :guestCreatorId')->
				andWhere('LOWER(c.authorEmail) = :email')->
				setParameter('guestCreatorId', '0')->
				setParameter('email', mb_strtolower(trim($normalizedEmail)));
		} else {
			return false;
		}

		return null !== $qb->getQuery()->getOneOrNullResult();
	}

	/**
	 * @return array{items: list<Comment>, total: int}
	 */
	public function findForModerationQueue(
		int $siteId,
		?string $status = null,
		?int $targetId = null,
		?string $targetType = null,
		?string $search = null,
		int $page = 1,
		int $perPage = 25,
	): array {
		$page = max(1, $page);
		$perPage = max(1, min(100, $perPage));

		$baseQb = $this->createQueryBuilder('c', ['filterByPublished' => false]);
		$baseQb->where('c.siteId = :siteId')->
			setParameter('siteId', $siteId);

		if (null !== $status && '' !== $status && 'all' !== $status) {
			$baseQb->andWhere('c.publishState = :status')->
				setParameter('status', $status);
		}
		if (null !== $targetId && $targetId > 0) {
			$baseQb->andWhere('c.targetId = :targetId')->
				setParameter('targetId', (string) $targetId);
		}
		if (null !== $targetType && '' !== trim($targetType)) {
			$baseQb->andWhere('c.targetType = :targetType')->
				setParameter('targetType', trim($targetType));
		}
		if (null !== $search && '' !== trim($search)) {
			$needle = '%'.mb_strtolower(trim($search)).'%';
			$baseQb->andWhere('LOWER(c.bodyText) LIKE :search OR LOWER(c.authorName) LIKE :search OR LOWER(c.authorEmail) LIKE :search')->
				setParameter('search', $needle);
		}

		$countQb = clone $baseQb;
		$total = (int) $countQb->select('COUNT(c.id)')->getQuery()->getSingleScalarResult();

		$itemsQb = clone $baseQb;
		/** @var list<Comment> $items */
		$items = $itemsQb->
			orderBy('c.createdDate', \SortDirection::Descending)->
			addOrderBy('c.id', \SortDirection::Descending)->
			setFirstResult(($page - 1) * $perPage)->
			setMaxResults($perPage)->
			getQuery()->
			getResult();

		return [
			'items' => $items,
			'total' => $total,
		];
	}
}
