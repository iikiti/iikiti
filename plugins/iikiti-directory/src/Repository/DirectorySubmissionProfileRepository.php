<?php

declare(strict_types=1);

namespace iikiti\Extension\Directory\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use iikiti\Extension\Directory\Entity\DirectorySubmissionProfile;

/**
 * @extends ServiceEntityRepository<DirectorySubmissionProfile>
 */
final class DirectorySubmissionProfileRepository extends ServiceEntityRepository
{
	public function __construct(ManagerRegistry $registry)
	{
		parent::__construct($registry, DirectorySubmissionProfile::class);
	}

	public function findEnabledBySiteAndSlug(int $siteId, string $slug): ?DirectorySubmissionProfile
	{
		return $this->findOneBy(['siteId' => $siteId, 'slug' => strtolower(trim($slug)), 'enabled' => true]);
	}

	public function findBySiteAndFormId(int $siteId, int $formId): ?DirectorySubmissionProfile
	{
		return $this->findOneBy(['siteId' => $siteId, 'formId' => $formId]);
	}
}
