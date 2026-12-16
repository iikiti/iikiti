<?php

declare(strict_types=1);

namespace iikiti\CMS\Repository\Pipeline;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use iikiti\CMS\Entity\Pipeline\PipelineBinding;

/**
 * @extends ServiceEntityRepository<PipelineBinding>
 */
class PipelineBindingRepository extends ServiceEntityRepository
{
	public function __construct(ManagerRegistry $registry)
	{
		parent::__construct($registry, PipelineBinding::class);
	}

	/**
	 * @return list<PipelineBinding>
	 */
	public function findEnabledForContext(int $siteId, string $contextType, string $contextId): array
	{
		return $this->findBy(
			[
				'siteId' => $siteId,
				'contextType' => $contextType,
				'contextId' => $contextId,
				'enabled' => true,
			],
			['priority' => 'ASC', 'id' => 'ASC'],
		);
	}
}
