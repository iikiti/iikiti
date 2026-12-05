<?php

declare(strict_types=1);

namespace iikiti\Extension\ConsentManagement\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use iikiti\Extension\ConsentManagement\Entity\ConsentGroup;
use iikiti\Extension\ConsentManagement\Entity\ConsentGroupSite;

/**
 * @extends ServiceEntityRepository<ConsentGroup>
 */
class ConsentGroupRepository extends ServiceEntityRepository
{
	public function __construct(ManagerRegistry $registry)
	{
		parent::__construct($registry, ConsentGroup::class);
	}

	public function findForSiteId(int $siteId): ?ConsentGroup
	{
		$mapping = $this->getEntityManager()->getRepository(ConsentGroupSite::class)->findOneBy(['siteId' => $siteId]);
		if (null === $mapping) {
			return null;
		}

		return $this->find($mapping->getConsentGroupId());
	}

	/**
	 * @return list<int>
	 */
	public function findSiteIdsForGroup(int $groupId): array
	{
		$rows = $this->getEntityManager()->getRepository(ConsentGroupSite::class)->findBy(['consentGroupId' => $groupId]);

		return array_map(static fn (ConsentGroupSite $s): int => $s->getSiteId(), $rows);
	}
}
