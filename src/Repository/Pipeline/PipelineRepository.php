<?php

declare(strict_types=1);

namespace iikiti\CMS\Repository\Pipeline;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use iikiti\CMS\Entity\Pipeline\Pipeline;

/**
 * @extends ServiceEntityRepository<Pipeline>
 */
class PipelineRepository extends ServiceEntityRepository
{
	public function __construct(ManagerRegistry $registry)
	{
		parent::__construct($registry, Pipeline::class);
	}

	public function findOneBySiteAndSlug(int $siteId, string $slug): ?Pipeline
	{
		return $this->findOneBy(['siteId' => $siteId, 'slug' => $slug]);
	}

	public function findOneBySiteAndDefinitionKey(int $siteId, string $definitionKey): ?Pipeline
	{
		return $this->findOneBy(['siteId' => $siteId, 'definitionKey' => $definitionKey]);
	}

	/**
	 * @return list<Pipeline>
	 */
	public function findBySiteAndContext(int $siteId, string $contextType, string $contextId): array
	{
		return $this->findBy(
			['siteId' => $siteId, 'contextType' => $contextType, 'contextId' => $contextId],
			['name' => 'ASC'],
		);
	}
}
