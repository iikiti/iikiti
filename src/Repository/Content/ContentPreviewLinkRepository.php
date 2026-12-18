<?php

declare(strict_types=1);

namespace iikiti\CMS\Repository\Content;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use iikiti\CMS\Entity\Content\ContentPreviewLink;

/**
 * @extends ServiceEntityRepository<ContentPreviewLink>
 */
class ContentPreviewLinkRepository extends ServiceEntityRepository
{
	public function __construct(ManagerRegistry $registry)
	{
		parent::__construct($registry, ContentPreviewLink::class);
	}

	public function findByTokenId(string $tokenId): ?ContentPreviewLink
	{
		return $this->findOneBy(['tokenId' => $tokenId]);
	}

	/** @return list<ContentPreviewLink> */
	public function findForObject(int $objectId, bool $includeInactive = false): array
	{
		$qb = $this->createQueryBuilder('l')->
			where('l.objectId = :objectId')->
			setParameter('objectId', $objectId)->
			orderBy('l.createdAt', \SortDirection::Descending);

		if (!$includeInactive) {
			$qb->andWhere('l.revokedAt IS NULL')->
				andWhere('l.expiresAt > :now')->
				setParameter('now', new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
		}

		return $qb->getQuery()->getResult();
	}
}
