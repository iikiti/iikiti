<?php

declare(strict_types=1);

namespace iikiti\CMS\Repository\Notification;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use iikiti\CMS\Entity\Notification\Notification;

/**
 * @extends ServiceEntityRepository<Notification>
 */
class NotificationRepository extends ServiceEntityRepository
{
	public function __construct(ManagerRegistry $registry)
	{
		parent::__construct($registry, Notification::class);
	}

	public function countUnreadForUser(int $userId, ?int $siteId = null): int
	{
		$qb = $this->createQueryBuilder('n')->
			select('COUNT(n.id)')->
			where('n.recipientUserId = :userId')->
			andWhere('n.inAppVisible = :visible')->
			andWhere('n.readAt IS NULL')->
			andWhere('n.archivedAt IS NULL')->
			setParameter('userId', $userId)->
			setParameter('visible', true);

		if (null !== $siteId && $siteId > 0) {
			$qb->andWhere('(n.siteId = :siteId OR n.siteId = 0)')->
				setParameter('siteId', $siteId);
		}

		return (int) $qb->getQuery()->getSingleScalarResult();
	}

	/**
	 * @return list<Notification>
	 */
	public function findForUser(
		int $userId,
		string $status = 'all',
		?string $category = null,
		?int $siteId = null,
		int $limit = 30,
		int $offset = 0,
	): array {
		$qb = $this->createQueryBuilder('n')->
			where('n.recipientUserId = :userId')->
			andWhere('n.inAppVisible = :visible')->
			setParameter('userId', $userId)->
			setParameter('visible', true)->
			orderBy('n.createdAt', 'DESC')->
			addOrderBy('n.id', 'DESC')->
			setMaxResults(max(1, min(100, $limit)))->
			setFirstResult(max(0, $offset));

		if ('unread' === $status) {
			$qb->andWhere('n.readAt IS NULL')->andWhere('n.archivedAt IS NULL');
		} elseif ('archived' === $status) {
			$qb->andWhere('n.archivedAt IS NOT NULL');
		} else {
			$qb->andWhere('n.archivedAt IS NULL');
		}

		if (null !== $category && '' !== $category) {
			$qb->andWhere('n.category = :category')->setParameter('category', $category);
		}

		if (null !== $siteId && $siteId > 0) {
			$qb->andWhere('(n.siteId = :siteId OR n.siteId = 0)')->setParameter('siteId', $siteId);
		}

		/** @var list<Notification> */
		return $qb->getQuery()->getResult();
	}
}
