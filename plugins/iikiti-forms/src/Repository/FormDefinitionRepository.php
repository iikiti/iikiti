<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use iikiti\Extension\Forms\Entity\FormDefinition;

/**
 * @extends ServiceEntityRepository<FormDefinition>
 */
class FormDefinitionRepository extends ServiceEntityRepository
{
	public function __construct(ManagerRegistry $registry)
	{
		parent::__construct($registry, FormDefinition::class);
	}

	public function findActiveBySiteAndSlug(int $siteId, string $slug): ?FormDefinition
	{
		$row = $this->findOneBy([
			'siteId' => $siteId,
			'slug' => strtolower(trim($slug)),
			'status' => FormDefinition::STATUS_ACTIVE,
		]);

		return $row instanceof FormDefinition ? $row : null;
	}

	public function findBySiteAndWorkflowKey(int $siteId, string $workflowKey): ?FormDefinition
	{
		$row = $this->findOneBy([
			'siteId' => $siteId,
			'captureWorkflowKey' => trim($workflowKey),
			'status' => FormDefinition::STATUS_ACTIVE,
		]);

		return $row instanceof FormDefinition ? $row : null;
	}
}
