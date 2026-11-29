<?php

declare(strict_types=1);

namespace iikiti\CMS\Repository\Content;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use iikiti\CMS\Entity\Content\WorkflowRecommendationState;

/**
 * @extends ServiceEntityRepository<WorkflowRecommendationState>
 */
class WorkflowRecommendationStateRepository extends ServiceEntityRepository
{
	public function __construct(ManagerRegistry $registry)
	{
		parent::__construct($registry, WorkflowRecommendationState::class);
	}
}
