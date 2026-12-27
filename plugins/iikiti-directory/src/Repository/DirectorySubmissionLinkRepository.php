<?php

declare(strict_types=1);

namespace iikiti\Extension\Directory\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use iikiti\Extension\Directory\Entity\DirectorySubmissionLink;

/**
 * @extends ServiceEntityRepository<DirectorySubmissionLink>
 */
final class DirectorySubmissionLinkRepository extends ServiceEntityRepository
{
	public function __construct(ManagerRegistry $registry)
	{
		parent::__construct($registry, DirectorySubmissionLink::class);
	}

	public function findBySiteAndEntryId(int $siteId, int $entryId): ?DirectorySubmissionLink
	{
		return $this->findOneBy(['siteId' => $siteId, 'entryId' => $entryId], ['id' => 'DESC']);
	}
}
