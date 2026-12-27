<?php

declare(strict_types=1);

namespace iikiti\Extension\Directory\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use iikiti\Extension\Directory\Entity\DirectoryDefinition;

/**
 * @extends ServiceEntityRepository<DirectoryDefinition>
 */
final class DirectoryDefinitionRepository extends ServiceEntityRepository
{
	public function __construct(ManagerRegistry $registry)
	{
		parent::__construct($registry, DirectoryDefinition::class);
	}

	public function findEnabledBySiteAndSlug(int $siteId, string $slug): ?DirectoryDefinition
	{
		return $this->findOneBy(['siteId' => $siteId, 'slug' => strtolower(trim($slug)), 'enabled' => true]);
	}
}
