<?php

declare(strict_types=1);

namespace iikiti\CMS\Repository\Content;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use iikiti\CMS\Entity\Content\ContentReleasePreviewLink;

/**
 * @extends ServiceEntityRepository<ContentReleasePreviewLink>
 */
class ContentReleasePreviewLinkRepository extends ServiceEntityRepository
{
	public function __construct(ManagerRegistry $registry)
	{
		parent::__construct($registry, ContentReleasePreviewLink::class);
	}

	public function findByTokenId(string $tokenId): ?ContentReleasePreviewLink
	{
		return $this->findOneBy(['tokenId' => $tokenId]);
	}

	/** @return list<ContentReleasePreviewLink> */
	public function findForRelease(int $releaseId, bool $includeInactive = false): array
	{
		$qb = $this->createQueryBuilder('l')->
			where('l.releaseId = :releaseId')->
			setParameter('releaseId', $releaseId)->
			orderBy('l.createdAt', \SortDirection::Descending);

		if (!$includeInactive) {
			$qb->andWhere('l.revokedAt IS NULL')->
				andWhere('l.expiresAt > :now')->
				setParameter('now', new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
		}

		/** @var list<ContentReleasePreviewLink> $rows */
		$rows = $qb->getQuery()->getResult();

		return $rows;
	}
}
