<?php

declare(strict_types=1);

namespace iikiti\CMS\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use iikiti\CMS\Entity\SettingsStateMeta;

/**
 * @extends ServiceEntityRepository<SettingsStateMeta>
 */
class SettingsStateMetaRepository extends ServiceEntityRepository
{
	public function __construct(ManagerRegistry $registry)
	{
		parent::__construct($registry, SettingsStateMeta::class);
	}
}
