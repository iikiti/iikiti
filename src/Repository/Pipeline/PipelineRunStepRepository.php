<?php

declare(strict_types=1);

namespace iikiti\CMS\Repository\Pipeline;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use iikiti\CMS\Entity\Pipeline\PipelineRun;
use iikiti\CMS\Entity\Pipeline\PipelineRunStep;

/**
 * @extends ServiceEntityRepository<PipelineRunStep>
 */
class PipelineRunStepRepository extends ServiceEntityRepository
{
	public function __construct(ManagerRegistry $registry)
	{
		parent::__construct($registry, PipelineRunStep::class);
	}

	/**
	 * @return list<PipelineRunStep>
	 */
	public function findByRunOrdered(PipelineRun $run): array
	{
		return $this->findBy(['run' => $run], ['startedAt' => 'ASC', 'id' => 'ASC']);
	}
}
