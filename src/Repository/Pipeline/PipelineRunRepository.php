<?php

declare(strict_types=1);

namespace iikiti\CMS\Repository\Pipeline;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use iikiti\CMS\Entity\Pipeline\PipelineRun;

/**
 * @extends ServiceEntityRepository<PipelineRun>
 */
class PipelineRunRepository extends ServiceEntityRepository
{
	public function __construct(ManagerRegistry $registry)
	{
		parent::__construct($registry, PipelineRun::class);
	}

	public function findOneByUuid(string $runUuid): ?PipelineRun
	{
		return $this->findOneBy(['runUuid' => $runUuid]);
	}

	public function findOneByIdempotencyKey(int $siteId, int $pipelineId, string $idempotencyKey): ?PipelineRun
	{
		return $this->findOneBy([
			'siteId' => $siteId,
			'pipeline' => $pipelineId,
			'idempotencyKey' => $idempotencyKey,
		]);
	}
}
