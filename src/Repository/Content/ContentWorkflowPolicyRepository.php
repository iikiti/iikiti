<?php

declare(strict_types=1);

namespace iikiti\CMS\Repository\Content;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use iikiti\CMS\Entity\Content\ContentWorkflowPolicy;

/**
 * @extends ServiceEntityRepository<ContentWorkflowPolicy>
 */
class ContentWorkflowPolicyRepository extends ServiceEntityRepository
{
	public function __construct(ManagerRegistry $registry)
	{
		parent::__construct($registry, ContentWorkflowPolicy::class);
	}

	public function findOneBySiteAndType(int $siteId, string $objectType): ?ContentWorkflowPolicy
	{
		return $this->findOneBy([
			'siteId' => $siteId,
			'objectType' => strtolower(trim($objectType)),
		]);
	}

	/** @return list<ContentWorkflowPolicy> */
	public function findForSiteAndGlobal(int $siteId): array
	{
		return $this->createQueryBuilder('p')->
			where('p.siteId = 0 OR p.siteId = :siteId')->
			setParameter('siteId', $siteId)->
			orderBy('p.siteId', \SortDirection::Ascending)->
			addOrderBy('p.objectType', \SortDirection::Ascending)->
			getQuery()->
			getResult();
	}
}
