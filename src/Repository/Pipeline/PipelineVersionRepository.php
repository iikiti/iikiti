<?php

declare(strict_types=1);

namespace iikiti\CMS\Repository\Pipeline;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use iikiti\CMS\Entity\Pipeline\Pipeline;
use iikiti\CMS\Entity\Pipeline\PipelineVersion;

/**
 * @extends ServiceEntityRepository<PipelineVersion>
 */
class PipelineVersionRepository extends ServiceEntityRepository
{
	public function __construct(ManagerRegistry $registry)
	{
		parent::__construct($registry, PipelineVersion::class);
	}

	public function getNextVersionNumber(Pipeline $pipeline): int
	{
		$max = $this->createQueryBuilder('v')
			->select('MAX(v.versionNumber)')
			->where('v.pipeline = :pipeline')
			->setParameter('pipeline', $pipeline)
			->getQuery()
			->getSingleScalarResult();

		return ((int) $max) + 1;
	}

	/**
	 * @return list<PipelineVersion>
	 */
	public function findByPipelineOrdered(Pipeline $pipeline): array
	{
		return $this->findBy(['pipeline' => $pipeline], ['versionNumber' => 'DESC']);
	}
}
