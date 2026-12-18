<?php

declare(strict_types=1);

namespace iikiti\Extension\EditorialComments\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use iikiti\Extension\EditorialComments\Entity\EditorialCommentThread;

/**
 * @extends ServiceEntityRepository<EditorialCommentThread>
 */
class EditorialCommentThreadRepository extends ServiceEntityRepository
{
	public function __construct(ManagerRegistry $registry)
	{
		parent::__construct($registry, EditorialCommentThread::class);
	}

	/**
	 * @return list<EditorialCommentThread>
	 */
	public function findForTarget(
		int $siteId,
		string $contextType,
		int $contextId,
		?string $status = null,
		?string $blockId = null,
		?string $locale = null,
	): array {
		$qb = $this->createQueryBuilder('t')->
			where('t.siteId = :siteId')->
			andWhere('t.contextType = :contextType')->
			andWhere('t.contextId = :contextId')->
			setParameter('siteId', $siteId)->
			setParameter('contextType', $contextType)->
			setParameter('contextId', $contextId)->
			orderBy('t.lastActivityAt', 'DESC');

		if (null !== $status && in_array($status, [EditorialCommentThread::STATUS_OPEN, EditorialCommentThread::STATUS_RESOLVED], true)) {
			$qb->andWhere('t.status = :status')->setParameter('status', $status);
		}
		if (null !== $blockId && '' !== $blockId) {
			$qb->andWhere('t.blockId = :blockId')->setParameter('blockId', $blockId);
		}
		if (null !== $locale && '' !== $locale) {
			$qb->andWhere('(t.contentLocale = :locale OR t.contentLocale IS NULL)')->setParameter('locale', $locale);
		}

		/** @var list<EditorialCommentThread> $rows */
		$rows = $qb->getQuery()->getResult();

		return $rows;
	}

	public function countOpenForTarget(int $siteId, string $contextType, int $contextId, ?string $locale = null): int
	{
		$qb = $this->createQueryBuilder('t')->
			select('COUNT(t.id)')->
			where('t.siteId = :siteId')->
			andWhere('t.contextType = :contextType')->
			andWhere('t.contextId = :contextId')->
			andWhere('t.status = :status')->
			setParameter('siteId', $siteId)->
			setParameter('contextType', $contextType)->
			setParameter('contextId', $contextId)->
			setParameter('status', EditorialCommentThread::STATUS_OPEN);

		if (null !== $locale && '' !== $locale) {
			$qb->andWhere('(t.contentLocale = :locale OR t.contentLocale IS NULL)')->setParameter('locale', $locale);
		}

		return (int) $qb->getQuery()->getSingleScalarResult();
	}
}
